<?php

declare(strict_types=1);

namespace Devanox\Core\Models;

use Devanox\Core\Helpers\App;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Devanox\Core\Traits\Models\CentralConnection;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

use function Devanox\Core\Helpers\tenancy;

/**
 * @property int $id
 * @property int $revision
 * @property int $refresh_failures
 * @property Carbon|null $refresh_after
 * @property string|null $license_uuid
 * @property int|null $activation_id
 * @property string $key
 * @property string|null $purchase_code
 * @property string $type
 * @property Carbon|null $purchase_at
 * @property Carbon|null $support_until
 * @property Carbon|null $expires_at
 * @property Carbon|null $grace_until
 * @property bool $update_notification
 * @property bool $is_module
 * @property string|null $module_name
 * @property Carbon|null $last_checked_at
 * @property string|null $signature
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> query()
 */
#[Guarded(['id'])]
final class License extends Model
{
    use CentralConnection;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    /**
     * Check if a valid license exists for the given module (or core if null).
     */
    public static function isValidLicense(?string $module = null): bool
    {
        if ($module === null ? LicenseConfig::isIssuerInstallation() : LicenseConfig::isIssuer()) {
            return true;
        }

        /** @var License|null $license */
        $license = self::query()
            ->when($module === null, fn (Builder $query) => $query->isCore())
            ->when($module !== null, fn (Builder $query) => $query->isModule((string) $module))
            ->first();

        return $license?->isValid() ?? false;
    }

    public static function verificationHour(): int
    {
        $appId = config('app.id');
        $url = config('app.url');
        $installation = (is_string($appId) || is_int($appId) ? (string) $appId : '') . '|' . (is_string($url) ? $url : '');

        return crc32(mb_strtolower($installation)) % 24;
    }

    /**
     * Check if the current license instance is valid.
     */
    public function isValid(): bool
    {
        return $this->verifiedClaims() !== null;
    }

    /**
     * Check if the license has active support.
     */
    public function hasActiveSupport(): bool
    {
        return $this->support_until !== null && $this->support_until->isFuture();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    public function casts(): array
    {
        return [
            'key' => 'string',
            'refresh_after' => 'datetime',
            'activation_id' => 'integer',
            'revision' => 'integer',
            'refresh_failures' => 'integer',
            'purchase_code' => 'string',
            'type' => 'string',
            'purchase_at' => 'datetime',
            'support_until' => 'datetime',
            'expires_at' => 'datetime',
            'grace_until' => 'datetime',
            'update_notification' => 'boolean',
            'is_module' => 'boolean',
            'module_name' => 'string',
            'last_checked_at' => 'datetime',
            'signature' => 'string',
            'status' => 'string',
        ];
    }

    /**
     * Validate the complete candidate before replacing a previously working license.
     */
    public function acceptsVerification(object $data): bool
    {
        return in_array($data->status ?? null, ['valid', 'active'], true)
            && ($data->id ?? null) === $this->key
            && is_string($data->uuid ?? null) && mb_strtolower($data->uuid) === $this->license_uuid
            && ($data->activation_id ?? null) === $this->activation_id
            && $this->isValid();
    }

    public function needsRefresh(): bool
    {
        if (in_array($this->status, ['invalid', 'revoked', 'suspended', 'released'], true)) {
            return false;
        }

        if ($this->refresh_after !== null) {
            return $this->refresh_after->lte(now());
        }

        $claims = $this->verifiedClaims();

        if ($claims === null || $this->last_checked_at === null) {
            return true;
        }

        $now = now('UTC');

        if ($this->last_checked_at->gte($now->copy()->startOfDay())) {
            return false;
        }

        $slot = $now->copy()->setTime(self::verificationHour(), 0);

        return $now->gte($slot)
            || (is_int($claims['exp']) && $claims['exp'] < $slot->getTimestamp()
                && $claims['exp'] <= $now->addHour()->getTimestamp());
    }

    public function invalidate(): void
    {
        $this->commitResult(['status' => 'invalid', 'signature' => null, 'refresh_after' => null]);
    }

    /** @param array<string, mixed> $attributes */
    public function commitResult(array $attributes): bool
    {
        $saved = self::query()->whereKey($this->id)
            ->where('revision', $this->getRawOriginal('revision'))
            ->where('key', $this->getRawOriginal('key'))
            ->update([...$attributes, 'revision' => $this->revision + 1]) === 1;

        if ($saved) {
            Cache::forget('license.valid.' . ($this->module_name ?? 'core'));
        }

        return $saved;
    }

    /** @return list<string> */
    public function verifiedFeatures(): array
    {
        $features = $this->verifiedClaims()['features'] ?? [];

        return is_array($features) ? array_values(array_filter($features, is_string(...))) : [];
    }

    /**
     * Scope a query to only include module licenses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function isModule(Builder $query, string $module): void
    {
        $query->where('is_module', true)->where('module_name', $module);
    }

    /**
     * Scope a query to only include core licenses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function isCore(Builder $query): void
    {
        $query->where('is_module', false);
    }

    /** @return array<string, mixed>|null */
    private function verifiedClaims(): ?array
    {
        if (empty($this->key) || ! in_array($this->status, ['valid', 'active'], true)
            || $this->purchase_at === null || $this->last_checked_at === null
            || ! is_string($this->signature) || $this->signature === '') {
            return null;
        }

        $hardExpiry = $this->grace_until ?? $this->expires_at;

        if ($hardExpiry !== null && $hardExpiry->lte(now())) {
            return null;
        }

        $payload = $this->offlinePayload($this->signature);

        if ($payload === null || $payload['sub'] !== $this->license_uuid
            || $payload['activation_id'] !== $this->activation_id
            || ! is_string($payload['key_hash']) || ! hash_equals(hash('sha256', $this->key), $payload['key_hash'])
            || $payload['license_exp'] !== $this->expires_at?->timestamp
            || $payload['grace_until'] !== $this->grace_until?->timestamp) {
            return null;
        }

        return $payload;
    }

    /** @return array<string, mixed>|null */
    private function offlinePayload(string $signature): ?array
    {
        $appId = config('app.id');
        $expectedProduct = is_string($appId) || is_int($appId) ? (string) $appId : null;
        $expectedModule = null;

        if ($this->is_module && is_string($this->module_name) && $this->module_name !== '') {
            $moduleId = Module::config($this->module_name)['id'] ?? null;
            $expectedModule = is_string($moduleId) || is_int($moduleId) ? (string) $moduleId : null;
        }

        $appUrl = tenancy()->centralUrl();
        $parsedHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
        $expectedDomain = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : null;

        if ($expectedProduct === null || $expectedProduct === '' || $expectedDomain === null
            || ($this->is_module && ($expectedModule === null || $expectedModule === ''))) {
            return null;
        }

        $payload = App::verifyOfflineToken(
            $signature,
            expectedProduct: $expectedProduct,
            expectedModule: $expectedModule,
            expectedDomain: $expectedDomain,
        );

        return ! $this->is_module && isset($payload['module']) ? null : $payload;
    }
}

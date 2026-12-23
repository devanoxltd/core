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

/**
 * @property int $id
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
        /** @var License|null $license */
        $license = self::query()
            ->when($module === null, fn (Builder $query) => $query->isCore())
            ->when($module !== null, fn (Builder $query) => $query->isModule((string) $module))
            ->first();

        return $license?->isValid() ?? false;
    }

    /**
     * Check if the current license instance is valid.
     */
    public function isValid(): bool
    {
        return $this->verifyValidity(LicenseConfig::publicKey(), LicenseConfig::offlineGraceDays());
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

    private function verifyValidity(?string $publicKey, int $graceDays): bool
    {
        if (empty($this->key) || $this->status === 'invalid' || $this->purchase_at === null) {
            return false;
        }

        $hardExpiry = $this->grace_until ?? $this->expires_at;

        if ($hardExpiry !== null && $hardExpiry->isPast()) {
            return false;
        }

        if (is_string($this->signature) && $this->signature !== '' && $publicKey !== null && $publicKey !== '') {
            return $this->hasValidOfflineSignature($this->signature);
        }

        return $graceDays <= 0 || ($this->last_checked_at !== null && $this->last_checked_at->gt(now()->subDays($graceDays)));
    }

    private function hasValidOfflineSignature(string $signature): bool
    {
        $appId = config('app.id');
        $expectedProduct = is_string($appId) || is_int($appId) ? (string) $appId : null;
        $expectedModule = null;

        if ($this->is_module && is_string($this->module_name) && $this->module_name !== '') {
            $moduleId = Module::config($this->module_name)['id'] ?? null;
            $expectedModule = is_string($moduleId) || is_int($moduleId) ? (string) $moduleId : null;
        }

        $appUrl = config('app.url');
        $parsedHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
        $expectedDomain = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : null;

        return App::verifyOfflineToken(
            $signature,
            expectedProduct: $expectedProduct,
            expectedModule: $expectedModule,
            expectedDomain: $expectedDomain,
        ) !== null;
    }
}

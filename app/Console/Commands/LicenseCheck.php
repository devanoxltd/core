<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands;

use Devanox\Core\Contracts\Models\Tenant;
use Devanox\Core\Helpers\App;
use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

use function Devanox\Core\Helpers\tenant;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

#[AsCommand(name: 'devanox:license-check', description: 'Check application license status')]
#[Description('Check application license status')]
#[Signature('devanox:license-check {--force : Force check all licenses ignoring last checked time}')]
final class LicenseCheck extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (tenant() instanceof Tenant) {
            error(__('core::module.central_only'));

            return self::FAILURE;
        }

        info(__('core::app.commands.license_check.checking'));

        // Clean up empty/garbage licenses in a single query
        $deleted = License::query()->whereNull('key')->orWhere('key', '')->delete();
        $deletedCount = is_numeric($deleted) ? (int) $deleted : 0;

        if ($deletedCount > 0) {
            warning(__('core::app.commands.license_check.deleted_garbage', ['count' => $deletedCount]));
        }

        $query = License::query();

        if (LicenseConfig::isIssuerFor(null)) {
            $query->where('is_module', true)->where('module_name', '!=', 'License');
        }

        $licenses = $query->whereIn('status', ['active', 'valid'])->lazyById();
        $checkedCount = 0;
        $hasErrors = false;

        foreach ($licenses as $license) {
            if ($license->is_module && ! Module::exist((string) $license->module_name)) {
                continue;
            }

            if (! $this->option('force') && ! $license->needsRefresh()) {
                warning(__('core::app.commands.license_check.skipped_recent', ['id' => $license->id]));

                continue;
            }

            $lock = Cache::lock('license.verify.' . ($license->module_name ?? 'core'), 60);

            if (! $lock->get()) {
                continue;
            }

            try {
                $current = $license->fresh();

                if ($current === null || ! in_array($current->status, ['active', 'valid'], true) || $current->revision !== $license->revision
                    || (! $this->option('force') && ! $current->needsRefresh())) {
                    continue;
                }

                if (! Str::isUuid($current->license_uuid ?? '') || ($current->activation_id ?? 0) < 1) {
                    $current->invalidate();
                    $hasErrors = true;
                    warning(__('core::app.commands.license_check.invalidated', ['id' => $current->id]));

                    continue;
                }

                $success = $this->checkLicenseStatus($current);

                if (! $success) {
                    $delay = [3600, 7200, 14400, 21600][min(3, $current->refresh_failures)];
                    $current->commitResult([
                        'refresh_after' => now()->addSeconds($delay - random_int(0, (int) ($delay / 4))),
                        'refresh_failures' => min(4, $current->refresh_failures + 1),
                    ]);
                }
            } finally {
                $lock->release();
            }

            if (! $success) {
                $hasErrors = true;
            }

            $checkedCount++;
        }

        if ($checkedCount === 0) {
            warning(__('core::app.commands.license_check.none_found'));
        } else {
            info(__('core::app.commands.license_check.finished', ['count' => $checkedCount]));
        }

        return $hasErrors ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Verify the license status with the central server.
     */
    private function checkLicenseStatus(License $license): bool
    {
        $verifyUrl = LicenseConfig::serverUrl() . '/api/license/verify';

        try {
            $appUrl = config('app.url');
            $parsedHost = is_string($appUrl) ? parse_url($appUrl, PHP_URL_HOST) : null;
            $domain = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : request()->getHost();
            $moduleId = null;

            if ($license->is_module) {
                $moduleId = Module::config((string) $license->module_name)['id'] ?? null;

                if (! is_string($moduleId) || ! Str::isUuid($moduleId)) {
                    error(__('core::app.commands.license_check.module_id_missing', ['module' => $license->module_name]));

                    return false;
                }
            }

            $response = Http::acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->post($verifyUrl, [
                    'license' => $license->key,
                    'refresh' => true,
                    'activation_id' => $license->activation_id,
                    'application_id' => config('app.id'),
                    'module_id' => $moduleId,
                    'domain' => $domain,
                    'version' => config('app.version', '1.0.0'),
                    'include_offline_token' => true,
                ]);

            // Don't invalidate if the server is just down
            if ($response->serverError()) {
                warning(__('core::app.commands.license_check.server_unavailable', ['id' => $license->id]));

                return false;
            }

            if (App::isDenial($response)) {
                $license->invalidate();
                warning(__('core::app.commands.license_check.invalidated', ['id' => $license->id]));

                return false;
            }

            if (! $response->successful() || $response->json('status') !== 'success') {
                warning(__('core::app.commands.license_check.unexpected_response'));

                return false;
            }

            /** @var object{data: object{status?: string, purchase_code?: string|null, type?: string, purchase_at?: string|null, support_until?: string|null, expires_at?: string|null, grace_until?: string|null, offline_token?: object{token?: string}|null}}|null $responseObj */
            $responseObj = $response->object();
            $data = is_object($responseObj) && property_exists($responseObj, 'data') ? $responseObj->data : null;

            if (! is_object($data)) {
                warning(__('core::app.commands.license_check.invalid_response_data'));

                return false;
            }

            if (! App::storeVerification($license, $data, true)) {
                warning(__('core::app.commands.license_check.invalid_response_data'));

                return false;
            }

            info(__('core::app.commands.license_check.checked', ['id' => $license->id]));

            return true;
        } catch (Throwable $throwable) {
            error(__('core::app.commands.license_check.check_failed', ['id' => $license->id, 'type' => $throwable::class]));

            Log::error('License check failed', [
                'license_id' => $license->id,
                'exception_type' => $throwable::class,
            ]);

            return false;
        }
    }
}

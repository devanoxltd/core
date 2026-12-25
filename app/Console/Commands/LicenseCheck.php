<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands;

use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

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

        $licenses = $query->cursor();
        $checkedCount = 0;
        $hasErrors = false;

        foreach ($licenses as $license) {
            if (! $this->option('force') && ! $license->needsRefresh()) {
                warning(__('core::app.commands.license_check.skipped_recent', ['id' => $license->id]));

                continue;
            }

            $success = $this->checkLicenseStatus($license);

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

                if (! is_string($moduleId) && ! is_int($moduleId)) {
                    error(__('core::app.commands.license_check.module_id_missing', ['module' => $license->module_name]));

                    return false;
                }
            }

            $response = Http::acceptJson()
                ->withoutRedirecting()
                ->timeout(10)
                ->retry(3, 100, throw: false)
                ->post($verifyUrl, [
                    'license' => $license->key,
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

            if (in_array($response->status(), [403, 404], true) && $response->json('status') === 'error') {
                $license->update(['status' => 'invalid']);
                Cache::forget($license->is_module ? 'license.valid.' . $license->module_name : 'license.valid.core');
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

            $offlineToken = property_exists($data, 'offline_token')
                && is_object($data->offline_token)
                && is_string($data->offline_token->token ?? null)
                && $data->offline_token->token !== ''
                ? $data->offline_token->token
                : null;

            $license->fill([
                'status' => $data->status ?? 'valid',
                'purchase_code' => $data->purchase_code ?? $license->purchase_code,
                'type' => $data->type ?? $license->type,
                'purchase_at' => $data->purchase_at ?? $license->purchase_at,
                'support_until' => property_exists($data, 'support_until') ? $data->support_until : $license->support_until,
                'expires_at' => property_exists($data, 'expires_at') ? $data->expires_at : $license->expires_at,
                'grace_until' => property_exists($data, 'grace_until') ? $data->grace_until : $license->grace_until,
                'signature' => $offlineToken,
                'last_checked_at' => now(),
            ]);

            if (! $license->acceptsVerification($data)) {
                warning(__('core::app.commands.license_check.invalid_response_data'));

                return false;
            }

            $license->save();
            Cache::forget($license->is_module ? 'license.valid.' . $license->module_name : 'license.valid.core');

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

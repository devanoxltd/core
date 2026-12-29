<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands;

use Devanox\Core\Contracts\Models\Tenant as TenantContract;
use Devanox\Core\Enums\Tenant\Status;
use Devanox\Core\Exceptions\TenantContextException;
use Devanox\Core\Support\Module;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;

use function Devanox\Core\Helpers\tenancy;

#[Description('Execute an artisan command for a specific tenant')]
#[Signature('tenant {artisanCommand : The command to execute} {--tenant= : The tenant to execute the command for} {--module= : Limit execution to active tenants with this module available}')]
final class TenantCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (config('tenancy.enabled', false) !== true) {
            $this->error(__('core::tenancy.commands.queue.tenancy_required'));

            return Command::FAILURE;
        }

        $tenant = $this->option('tenant');
        $module = $this->option('module');

        /** @var class-string<TenantContract&Model> $tenantClass */
        $tenantClass = config('tenancy.models.tenant', \Devanox\Core\Models\Tenant::class);

        /** @var string $tenantKeyName */
        $tenantKeyName = (new $tenantClass)->getKeyName();

        /** @var Builder<TenantContract&Model> $query */
        $query = $tenantClass::query();

        $tenants = $query
            ->with([
                'domains',
            ])
            ->when($module !== null, static fn (Builder $query) => $query->where('status', Status::Active->value))
            ->when($tenant !== null, fn (Builder $query) => $query->where($tenantKeyName, $tenant));

        if (! $tenants->exists()) {
            if ($module !== null && $tenant === null) {
                return Command::SUCCESS;
            }

            $this->error(__('core::tenancy.commands.run.no_tenants'));

            return Command::FAILURE;
        }

        $exitCode = Command::SUCCESS;

        foreach ($tenants->cursor() as $tenant) {
            /** @var TenantContract&Model $tenant */
            try {
                tenancy()->run($tenant, function () use (&$exitCode, $module): void {
                    if ($module !== null && (! is_string($module) || ! Module::isAvailable($module))) {
                        return;
                    }

                    $code = $this->runArtisanCommand();

                    if ($code !== Command::SUCCESS) {
                        $exitCode = $code;
                    }
                });
            } catch (TenantContextException $exception) {
                report($exception);
                $this->error($exception->getMessage());
                $exitCode = Command::FAILURE;
            }
        }

        return $exitCode;
    }

    private function runArtisanCommand(): int
    {
        $tenant = tenancy()->tenant;

        if (! $tenant instanceof TenantContract) {
            $this->error(__('core::tenancy.commands.run.no_tenant_set'));

            return Command::FAILURE;
        }

        $tenantKey = $tenant->getKey();

        $this->info(__('core::tenancy.commands.run.running_for_tenant', [
            'name' => (string) $tenant->name,
            'id' => is_scalar($tenantKey) ? (string) $tenantKey : '',
        ]));

        $artisanCommand = $this->argument('artisanCommand');

        if (! is_string($artisanCommand)) {
            $this->error(__('core::tenancy.commands.run.invalid_command'));

            return Command::FAILURE;
        }

        $artisanCommand = addslashes($artisanCommand);

        $this->info(__('core::tenancy.commands.run.executing', ['command' => $artisanCommand]));
        $this->info('----------------------------------------');

        $result = Artisan::call($artisanCommand, outputBuffer: $this->output->getOutput());

        $this->info('----------------------------------------');
        $this->newLine();

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands\Module;

use Devanox\Core\Models\License;
use Devanox\Core\Support\LicenseConfig;
use Devanox\Core\Support\Module;
use Exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\warning;

#[AsCommand(name: 'module:enable', description: 'Enable a module')]
#[Description('Enable a module')]
#[Signature('module:enable {module?} {--all : Enable all modules} {--force : Force the operation to run when in production}')]
final class Enable extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        /** @var string|null $module */
        $module = $this->argument('module');
        $enableAll = (bool) $this->option('all');
        $force = (bool) $this->option('force');

        if (! $module && ! $enableAll) {
            $module = $this->promptForModule();

            if (! $module) {
                return Command::SUCCESS;
            }
        }

        if ($enableAll) {
            return $this->enableAllModules($force);
        }

        return $this->enableSingleModule((string) $module);
    }

    /**
     * Prompt the user to select a module to enable.
     */
    private function promptForModule(): ?string
    {
        /** @var array<int|string, string> $disabledModules */
        $disabledModules = Module::get()
            ->reject(fn (object $m): bool => (bool) $m->enabled)
            ->pluck('name')
            ->toArray();

        if (empty($disabledModules)) {
            warning(__('core::module.commands.enable.none_disabled'));

            return null;
        }

        return (string) select(
            label: __('core::module.commands.enable.prompt_select'),
            options: $disabledModules,
        );
    }

    /**
     * Enable all valid modules.
     */
    private function enableAllModules(bool $force): int
    {
        if (! $force) {
            $confirmed = confirm(__('core::module.commands.enable.confirm_all'));

            if (! $confirmed) {
                info(__('core::module.commands.action_canceled'));

                return Command::SUCCESS;
            }
        }

        $licenses = License::query()->where('is_module', true)->get();

        $hasErrors = false;

        Module::get()->each(function (object $m) use ($licenses, &$hasErrors): void {
            if ($m->enabled) {
                warning(__('core::module.commands.enable.already_enabled', ['module' => $m->name]));
            } else {
                /** @var License|null $license */
                $license = $licenses->firstWhere('module_name', $m->name);

                if (! LicenseConfig::isIssuerFor($m->name) && ! $license?->isValid()) {
                    error(__('core::module.commands.enable.invalid_license', ['module' => $m->name]));
                    $hasErrors = true;
                } else {
                    try {
                        Module::enable($m->name);
                        info(__('core::module.commands.enable.enabled', ['module' => $m->name]));
                    } catch (Exception $e) {
                        error(__('core::module.commands.enable.failed', ['module' => $m->name, 'error' => $e->getMessage()]));
                        $hasErrors = true;
                    }
                }
            }
        });

        if ($hasErrors) {
            warning(__('core::module.commands.finished_with_errors'));

            return Command::FAILURE;
        }

        info(__('core::module.commands.enable.all_processed'));

        return Command::SUCCESS;
    }

    /**
     * Enable a single module.
     */
    private function enableSingleModule(string $module): int
    {
        $module = Str::studly($module);

        if (! Module::exist($module)) {
            error(__('core::module.commands.does_not_exist', ['module' => $module]));

            return Command::FAILURE;
        }

        if (Module::isEnabled($module)) {
            warning(__('core::module.commands.enable.already_enabled', ['module' => $module]));

            return Command::SUCCESS;
        }

        if (! License::isValidLicense($module)) {
            error(__('core::module.commands.enable.invalid_license', ['module' => $module]));

            return Command::FAILURE;
        }

        try {
            Module::enable($module);
            info(__('core::module.commands.enable.enabled', ['module' => $module]));
        } catch (Exception $exception) {
            error(__('core::module.commands.enable.failed', ['module' => $module, 'error' => $exception->getMessage()]));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}

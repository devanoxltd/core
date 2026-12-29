<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands\Module;

use Devanox\Core\Support\Module;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function Devanox\Core\Helpers\tenant;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

#[AsCommand(name: 'module:migrate', description: 'Migrate the module database')]
#[Description('Migrate the module database')]
#[Signature('module:migrate {module?} {--database= : The database connection to use} {--force : Force the operation to run when in production} {--pretend : Dump the SQL queries that would be run} {--seed : Indicates if the seed task should be re-run} {--step : Force the migrations to be run so they can be rolled back individually}')]
final class Migrate extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force') && ! confirm(__('core::module.commands.migrate.confirm_production'))) {
            warning(__('core::module.commands.action_canceled'));

            return Command::SUCCESS;
        }

        $modules = Module::get()->where('enabled', true);

        if (tenant() instanceof \Devanox\Core\Contracts\Models\Tenant) {
            $modules = $modules->filter(static fn (object $module): bool => Module::supportsContext($module->name, true));
        }

        /** @var string|null $moduleName */
        $moduleName = $this->argument('module');

        if ($moduleName) {
            $moduleName = Str::studly($moduleName);

            if (! Module::exist($moduleName)) {
                error(__('core::module.commands.does_not_exist', ['module' => $moduleName]));

                return Command::FAILURE;
            }

            $modules = $modules->where('name', $moduleName);

            if ($modules->isEmpty()) {
                warning(__('core::module.commands.migrate.disabled', ['module' => $moduleName]));

                return Command::FAILURE;
            }
        }

        if ($modules->isEmpty()) {
            warning(__('core::module.commands.migrate.none_enabled'));

            return Command::SUCCESS;
        }

        foreach ($modules as $module) {
            info(__('core::module.commands.migrate.migrating', ['module' => $module->name]));

            $exitCode = $this->runMigrateCommand($module->name);

            if ($exitCode !== Command::SUCCESS) {
                error(__('core::module.commands.migrate.failed', ['module' => $module->name]));

                return Command::FAILURE;
            }
        }

        info(__('core::module.commands.migrate.completed'));

        return Command::SUCCESS;
    }

    private function runMigrateCommand(string $module): int
    {
        $path = Module::pathFor($module, 'migrations');

        $path = str($path)->replace(base_path(DIRECTORY_SEPARATOR), '')->__toString();

        $options = [
            '--path' => $path,
            '--force' => true,
        ];

        if ($this->option('database')) {
            $options['--database'] = $this->option('database');
        }

        if ($this->option('pretend')) {
            $options['--pretend'] = true;
        }

        if ($this->option('seed')) {
            $options['--seed'] = true;
        }

        if ($this->option('step')) {
            $options['--step'] = true;
        }

        return $this->call('migrate', $options);
    }
}

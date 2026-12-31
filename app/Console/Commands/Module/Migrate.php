<?php

declare(strict_types=1);

namespace Devanox\Core\Console\Commands\Module;

use Devanox\Core\Contracts\Models\Tenant;
use Devanox\Core\Support\Module;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;
use Symfony\Component\Console\Attribute\AsCommand;

use function Devanox\Core\Helpers\tenant;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

/**
 * @phpstan-type ModuleInfo stdClass&object{id: ?string, name: string, prefix: string, enabled: bool, path: string, namespace: string, config: object{requiredModules?: array<int, string>}, is_valid: bool}
 */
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

        if (tenant() instanceof Tenant) {
            $modules = $modules->filter(static fn (object $module): bool => Module::supportsContext($module->name, true));
        }

        $targets = $modules;

        /** @var string|null $moduleName */
        $moduleName = $this->argument('module');

        if ($moduleName) {
            $moduleName = Str::studly($moduleName);

            if (! Module::exist($moduleName)) {
                error(__('core::module.commands.does_not_exist', ['module' => $moduleName]));

                return Command::FAILURE;
            }

            $targets = $modules->where('name', $moduleName);

            if ($targets->isEmpty()) {
                warning(__('core::module.commands.migrate.disabled', ['module' => $moduleName]));

                return Command::FAILURE;
            }
        }

        if ($modules->isEmpty()) {
            warning(__('core::module.commands.migrate.none_enabled'));

            return Command::SUCCESS;
        }

        foreach ($this->sortByDependencies($targets, $modules) as $module) {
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

    /**
     * Validate the entire dependency chain before running any migrations.
     *
     * @param  Collection<int, ModuleInfo>  $targets
     * @param  Collection<int, ModuleInfo>  $modules
     * @return array<string, ModuleInfo>
     */
    private function sortByDependencies(Collection $targets, Collection $modules): array
    {
        /** @var array<string, ModuleInfo> $byId */
        $byId = [];

        foreach ($modules as $module) {
            $id = is_string($module->id) ? mb_strtolower(mb_trim($module->id)) : '';

            if ($id !== '') {
                $byId[$id] = $module;
            }
        }

        /** @var array<string, ModuleInfo> $ordered */
        $ordered = [];

        /** @var array<string, true> $visiting */
        $visiting = [];

        foreach ($targets as $module) {
            $this->visitModule($module, $byId, $visiting, $ordered);
        }

        return $ordered;
    }

    /**
     * @param  ModuleInfo  $module
     * @param  array<string, ModuleInfo>  $byId
     * @param  array<string, true>  $visiting
     * @param  array<string, ModuleInfo>  $ordered
     */
    private function visitModule(stdClass $module, array $byId, array &$visiting, array &$ordered): void
    {
        if (isset($ordered[$module->name])) {
            return;
        }

        if (isset($visiting[$module->name])) {
            $this->fail(__('core::module.commands.migrate.circular_dependency', [
                'chain' => implode(' -> ', [...array_keys($visiting), $module->name]),
            ]));
        }

        $visiting[$module->name] = true;

        foreach ($module->config->requiredModules ?? [] as $requiredId) {
            $normalizedId = mb_strtolower(mb_trim($requiredId));

            if (! isset($byId[$normalizedId])) {
                if (! tenant() instanceof Tenant && ! $this->option('pretend')) {
                    Module::disable($module->name);
                }

                $this->fail(__('core::module.commands.migrate.unavailable_dependency', [
                    'module' => $module->name,
                    'required' => $normalizedId,
                ]));
            }

            $this->visitModule($byId[$normalizedId], $byId, $visiting, $ordered);
        }

        unset($visiting[$module->name]);
        $ordered[$module->name] = $module;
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

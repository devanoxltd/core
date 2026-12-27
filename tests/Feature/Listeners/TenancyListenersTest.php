<?php

declare(strict_types=1);

use Devanox\Core\Events\Tenant\Created as TenantCreatedEvent;
use Devanox\Core\Events\Tenant\DatabaseCreated as TenantDatabaseCreatedEvent;
use Devanox\Core\Events\Tenant\DatabaseMigrated;
use Devanox\Core\Listeners\Tenant\Created;
use Devanox\Core\Listeners\Tenant\DatabaseCreated;
use Devanox\Core\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

it('handles TenantCreated event and creates database', function (): void {
    $tenant = new Tenant;
    $tenant->id = 'test_tenant';

    $event = new TenantCreatedEvent($tenant);
    $listener = new Created;

    $called = false;
    Artisan::command('tenant:create-database {id}', function () use (&$called): int {
        $called = true;

        return 0;
    });

    $listener->handle($event);

    expect($called)->toBeTrue();
});

it('handles TenantDatabaseCreated event and runs migrations', function (): void {
    $tenant = new Tenant;
    $tenant->id = 'test_tenant';

    $event = new TenantDatabaseCreatedEvent($tenant);
    $listener = new DatabaseCreated;

    Event::fake([DatabaseMigrated::class]);
    $migrateCalled = false;
    $moduleMigrateCalled = false;

    Artisan::command('tenant {artisanCommand} {--tenant=}', function () use (&$migrateCalled, &$moduleMigrateCalled): int {
        if ($this->argument('artisanCommand') === 'migrate --path=database/migrations/tenant --force') {
            $migrateCalled = true;
        } elseif ($this->argument('artisanCommand') === 'module:migrate --force') {
            $moduleMigrateCalled = true;
        }

        return 0;
    });

    $listener->handle($event);

    Event::assertDispatched(DatabaseMigrated::class, fn (DatabaseMigrated $event): bool => $event->tenant === $tenant);
    expect($migrateCalled)->toBeTrue()
        ->and($moduleMigrateCalled)->toBeTrue();
});

it('stops provisioning if the initial migration fails', function (): void {
    $tenant = new Tenant;
    $tenant->id = 5;
    Event::fake([DatabaseMigrated::class]);
    $commands = [];
    Artisan::command('tenant {artisanCommand} {--tenant=}', function () use (&$commands): int {
        $commands[] = $this->argument('artisanCommand');

        return 1;
    });

    expect(fn () => (new DatabaseCreated)->handle(new TenantDatabaseCreatedEvent($tenant)))->toThrow(RuntimeException::class)
        ->and($commands)->toBe(['migrate --path=database/migrations/tenant --force']);
    Event::assertNotDispatched(DatabaseMigrated::class);
});

it('surfaces database creation and module migration errors for queue retries', function (): void {
    Event::fake([DatabaseMigrated::class]);
    $tenant = new Tenant;
    $tenant->id = 7;
    Artisan::command('tenant:create-database {id}', fn (): int => 1);
    Artisan::command('tenant {artisanCommand} {--tenant=}', function (): int {
        return $this->argument('artisanCommand') === 'module:migrate --force' ? 1 : 0;
    });

    expect(fn () => (new Created)->handle(new TenantCreatedEvent($tenant)))->toThrow(RuntimeException::class)
        ->and(fn () => (new DatabaseCreated)->handle(new TenantDatabaseCreatedEvent($tenant)))->toThrow(RuntimeException::class);
    Event::assertNotDispatched(DatabaseMigrated::class);
});

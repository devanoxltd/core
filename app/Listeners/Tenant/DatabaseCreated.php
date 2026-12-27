<?php

declare(strict_types=1);

namespace Devanox\Core\Listeners\Tenant;

use Devanox\Core\Events\Tenant\DatabaseCreated as TenantDatabaseCreatedEvent;
use Devanox\Core\Events\Tenant\DatabaseMigrated;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

#[Queue('tenant')]
final class DatabaseCreated implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    /**
     * Handle the event.
     */
    public function handle(TenantDatabaseCreatedEvent $event): void
    {
        if (Artisan::call('tenant', [
            'artisanCommand' => 'migrate --path=database/migrations/tenant --force',
            '--tenant' => $event->tenant->id,
        ]) !== 0) {
            throw new RuntimeException(__('core::tenancy.exceptions.context_initialization_failed'));
        }

        if (Artisan::call('tenant', [
            'artisanCommand' => 'module:migrate --force',
            '--tenant' => $event->tenant->id,
        ]) !== 0) {
            throw new RuntimeException(__('core::tenancy.exceptions.context_initialization_failed'));
        }

        event(new DatabaseMigrated($event->tenant));
    }
}

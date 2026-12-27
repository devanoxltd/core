<?php

declare(strict_types=1);

namespace Devanox\Core\Listeners\Tenant;

use Devanox\Core\Events\Tenant\Created as TenantCreatedEvent;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

#[Queue('tenant')]
final class Created implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    /**
     * Handle the event.
     */
    public function handle(TenantCreatedEvent $event): void
    {
        if (Artisan::call('tenant:create-database', ['id' => $event->tenant->getKey()]) !== 0) {
            throw new RuntimeException(__('core::tenancy.exceptions.context_initialization_failed'));
        }
    }
}

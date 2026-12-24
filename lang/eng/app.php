<?php

declare(strict_types=1);

return [
    'placeholder' => 'Core placeholder view.',
    'exception' => [
        'error' => 'Something went wrong. Please try again. If the problem persists, please contact support.',
    ],
    'about' => [
        'system' => [
            'title' => 'System Information',
            'app_version' => 'Application Version',
            'db_version' => 'Database Version',
            'php_version' => 'PHP Version',
            'laravel_version' => 'Laravel Version',
        ],
        'license' => [
            'title' => 'License Information',
            'key' => 'License Key',
            'purchase_code' => 'Purchase Code',
            'purchase_at' => 'Purchase Date',
            'support_until' => 'Support Expire Date',
            'expires_at' => 'License Expire Date',
            'type' => 'License Type',
            'expired' => 'Expired',
        ],
    ],
    'commands' => [
        'clean_up' => [
            'starting' => 'Starting application cleanup...',
            'dry_run' => 'DRY RUN MODE: No files will actually be modified or deleted.',
            'completed' => 'Cleanup completed successfully.',
            'no_logs' => 'No log files found.',
            'would_clear' => 'Would clear: :file',
            'clearing' => 'Clearing :file',
            'cleared' => 'Cleared :file',
            'clear_failed' => 'Failed to clear :file',
            'would_delete_old' => 'Would delete :count old log file(s) (older than :days days):',
            'deleting_old' => 'Deleting :count old log file(s) (older than :days days)',
            'deleted_old' => 'Deleted :count old log file(s)',
            'delete_old_failed' => 'Failed to delete old log file(s)',
        ],
        'license_check' => [
            'checking' => 'Checking licenses...',
            'deleted_garbage' => 'Deleted :count garbage license(s) with no key.',
            'skipped_recent' => 'License #:id skipped (recent).',
            'none_found' => 'No valid licenses found requiring a check.',
            'finished' => 'Finished checking :count license(s).',
            'module_id_missing' => 'Cannot check license: module identifier not found for [:module].',
            'server_unavailable' => 'License server unavailable (5xx error). Skipping license #:id.',
            'invalidated' => 'License #:id has been invalidated.',
            'unexpected_response' => 'License server returned an unexpected response; the existing license status was preserved.',
            'invalid_response_data' => 'License server returned invalid response data; the existing license status was preserved.',
            'checked' => 'License #:id checked successfully',
            'check_failed' => 'Failed to check license #:id (:type).',
        ],
        'migrate_check' => [
            'table_not_found' => 'Migration table not found.',
            'header_name' => 'Migration name',
            'header_status' => 'Status',
            'none_pending' => 'No pending migrations found.',
            'pending' => 'Pending',
        ],
    ],
];

<?php

declare(strict_types=1);

return [
    'unavailable' => 'Module :module is unavailable in this context.',
    'central_only' => 'Manage installation licenses and module state from the central application.',
    'requirements_not_fulfilled' => 'Module :module cannot be enabled due to unmet requirements.',
    'missing_required' => 'Module :module was disabled because required module ID :required is missing or disabled.',
    'duplicate_id' => 'Module :module shares identifier :id with enabled module :other.',
    'matches_app_id' => 'Module :module cannot reuse application identifier :id.',
    'commands' => [
        'action_canceled' => 'Action canceled.',
        'finished_with_errors' => 'Finished with some errors.',
        'does_not_exist' => 'Module :module does not exist!',
        'list' => [
            'none_found' => 'No modules found.',
            'header_module' => 'Module',
            'header_id' => 'ID',
            'header_version' => 'Version',
            'header_status' => 'Status',
            'enabled' => 'Enabled',
            'disabled' => 'Disabled',
        ],
        'enable' => [
            'none_disabled' => 'There are no disabled modules to enable.',
            'prompt_select' => 'Which module do you want to enable?',
            'confirm_all' => 'Are you sure you want to enable all modules?',
            'already_enabled' => 'Module :module is already enabled!',
            'invalid_license' => 'Module :module does not have a valid license!',
            'enabled' => 'Module :module enabled successfully!',
            'failed' => 'Failed to enable module :module: :error',
            'all_processed' => 'All valid modules processed successfully.',
        ],
        'disable' => [
            'issuer' => 'The central License module must remain enabled for issuer recovery.',
            'none_enabled' => 'There are no enabled modules to disable.',
            'prompt_select' => 'Which module do you want to disable?',
            'confirm_all' => 'Are you sure you want to disable all modules?',
            'already_disabled' => 'Module :module is already disabled!',
            'disabled' => 'Module :module disabled successfully!',
            'failed' => 'Failed to disable module :module: :error',
            'all_disabled' => 'All valid modules disabled successfully!',
        ],
        'migrate' => [
            'confirm_production' => 'Application is in production! Do you wish to run module migrations?',
            'disabled' => 'Module :module is disabled. Cannot run migrations for a disabled module.',
            'none_enabled' => 'No enabled modules found to migrate.',
            'circular_dependency' => 'Circular module dependency detected in :chain.',
            'unavailable_dependency' => 'Module :module requires unavailable module ID :required. Check that it is installed, enabled and available in this context.',
            'migrating' => 'Migrating module: :module',
            'failed' => 'Migration failed for module :module.',
            'completed' => 'Module migrations completed successfully.',
        ],
    ],
];

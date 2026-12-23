<?php

declare(strict_types=1);

/*
 * Package-internal read-only licensing settings.
 *
 * Intentionally kept inside app/Support (outside config/ and vendor:publish)
 * and never merged into Laravel's runtime config() repository so client
 * applications cannot override these values via config files, env(), or config()->set().
 */
return [
    'server_url' => 'https://devanox-activate.test', // TODO: update this URL to your production URL https://devanox.com / https://devworks.co.in
    'offline_grace_days' => 1,
    'public_key' => null,
    'key_id' => null,
    'previous_keys' => [],
];

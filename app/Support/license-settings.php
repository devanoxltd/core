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
    'server_url' => 'https://catalyst-laravel.test', // TODO: update this URL to your production URL https://devanox.com / https://devworks.co.in
    'offline_grace_days' => 1,
    'public_key' => 'I05X+rRW/X5akbIhI3+a+xpcNIKdFSKT+iLgkgBQ330=', // TODO: replace with your production Ed25519 public key before shipping
    'key_id' => 'cat-ed25519-20261222-4f86a5', // TODO: replace with your production Ed25519 key ID before shipping
    'previous_keys' => [],
];

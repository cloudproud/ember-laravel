<?php

return [
    'enabled' => env('EMBER_ENABLED', false),
    'driver' => env('EMBER_DRIVER', 'ini'),
    'node' => env('EMBER_NODE', ''),
    'service' => env('EMBER_SERVICE', env('APP_NAME', 'laravel')),
    'socket' => env('EMBER_SOCKET', '/run/ember/ember.sock'),
    'queue_path' => env('EMBER_QUEUE_PATH', ''),
    'schedule_drain' => env('EMBER_SCHEDULE_DRAIN', false),
    // Native sender only. The PHP worker's key file is never part of Laravel configuration.
    'key_file' => env('EMBER_KEY_FILE', ''),
    // Overrides the edge API URL in the connection key (native sender and PHP worker).
    'api_url' => env('EMBER_API_URL', ''),
    // Values to remove before hashing and sealing, and the HMAC key file for identities (native sender and PHP worker).
    'redact' => env('EMBER_REDACT', ''),
    'identity_key_file' => env('EMBER_IDENTITY_KEY_FILE', ''),
    'native_library' => env('EMBER_NATIVE_LIBRARY', '/opt/ember/libember_native.so'),
    'capture_limit' => env('EMBER_CAPTURE_LIMIT', 65536),
    'trusted_proxies' => env('EMBER_TRUSTED_PROXIES', ''),
    'actor' => env('EMBER_ACTOR', ''),
    'principal' => env('EMBER_PRINCIPAL', false),
    'traces' => env('EMBER_TRACES', true),
];

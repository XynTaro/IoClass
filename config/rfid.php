<?php

return [

    /*
    |--------------------------------------------------------------------------
    | RFID Device Token
    |--------------------------------------------------------------------------
    |
    | When set, ESP32 devices must send this value in the X-Device-Token header.
    | Leave empty to allow unauthenticated device access (local/dev only).
    |
    */

    'device_token' => env('RFID_DEVICE_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Multiple RFID Device Tokens
    |--------------------------------------------------------------------------
    |
    | Comma-separated list of allowed device tokens when using multiple ESP32s.
    | Takes precedence over device_token when set.
    | Lock a device to a section by including `sect-{sect_id}` (and an optional
    | human-readable section name suffix), e.g.:
    | RFID_DEVICE_TOKENS=esp32-sect-3-rizal,esp32-sect-4-bonifacio,esp32-admin
    |
    */

    'device_tokens' => env('RFID_DEVICE_TOKENS'),

    /*
    |--------------------------------------------------------------------------
    | Wireless capture TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | ESP32 scans are cached briefly so admin modals can poll and fill RFID UIDs.
    |
    */

    'capture_ttl' => (int) env('RFID_CAPTURE_TTL', 120),

    /*
    |--------------------------------------------------------------------------
    | Cloud Base URL & Offline Scan Queue
    |--------------------------------------------------------------------------
    |
    | When running a local fallback server (MySQL/MariaDB), RFID scans are also
    | queued in `offline_rfid_scans` and replayed to `cloud_url` when online.
    | Leave `offline_queue_enabled` null to auto-enable on local MySQL/MariaDB.
    |
    */

    'cloud_url' => rtrim((string) env('RFID_CLOUD_URL', 'https://ioclass-production-1n8wom.laravel.cloud'), '/'),

    'offline_queue_enabled' => env('RFID_OFFLINE_QUEUE_ENABLED'),

    /*
    |--------------------------------------------------------------------------
    | ESP32 HTTP timeout
    |--------------------------------------------------------------------------
    |
    | Laravel on Windows/OneDrive can be slow on first request. Set the ESP32
    | HTTPClient timeout to at least 30000 ms and use GET /api/rfid/ping to
    | test connectivity before scan/register.
    |
    */

];

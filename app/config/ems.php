<?php

return [

    /*
    | Which environment this server is. Stamped as `origin` on every record
    | created here so cloud and on-site data can be told apart after sync.
    | Allowed: cloud, onsite-main, onsite-backup.
    */
    'origin' => env('EMS_ORIGIN', 'cloud'),

    /* Data is stored in UTC; this zone is used when showing times to people. */
    'display_timezone' => env('APP_DISPLAY_TIMEZONE', 'Asia/Manila'),

    /* HMAC key for blind indexes. MUST be the same on cloud and on-site servers. */
    'blind_index_key' => env('EMS_BLIND_INDEX_KEY'),

    /*
    | Folder holding Ed25519 private keys (one file per key: <purpose>-<kid>.key).
    | The cloud holds the `ticket` key. On-site servers hold only `walkin` and
    | `bundle` keys. Never commit or copy the ticket key to on-site machines.
    */
    'keys_path' => env('EMS_KEYS_PATH', storage_path('keys')),

    'tickets' => [
        // Tickets stay valid this many hours after the event ends.
        'expiry_grace_hours' => (int) env('EMS_TICKET_EXPIRY_GRACE_HOURS', 6),
    ],

    'devices' => [
        'enrollment_ttl_minutes' => (int) env('EMS_ENROLLMENT_TTL_MINUTES', 30),
        'enrollment_max_failures' => 5,
        'credential_days' => (int) env('EMS_DEVICE_CREDENTIAL_DAYS', 30),
        'signature_skew_seconds' => 600,
        'stale_after_minutes' => 10,
        'low_battery_percent' => 20,
        'ticket_page_size' => 20000,
    ],

    'sync' => [
        // Shared secret for cloud <-> on-site sync (HMAC). Same value on both sides.
        'secret' => env('EMS_SYNC_SECRET'),
        // Base URL of the cloud server, used by on-site `ems:sync:pull` / `ems:sync:push`.
        'cloud_url' => env('EMS_CLOUD_URL'),
    ],

];

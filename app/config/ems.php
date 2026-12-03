<?php

return [

    /*
    | Which environment this server is. Stamped as `origin` on every record
    | created here so cloud and on-site data can be told apart after sync.
    | Allowed: cloud, onsite-main, onsite-backup.
    */
    'origin' => env('EMS_ORIGIN', 'cloud'),

    /*
    | Values below marked (setting) can be changed at runtime in
    | Configuration -> System settings (App\Support\SystemSettings); these are defaults.
    */
    'organization_name' => env('EMS_ORGANIZATION_NAME', 'Kingdom of Jesus Christ'), // (setting)

    /* Data is stored in UTC; this zone is used when showing times to people. (setting) */
    'display_timezone' => env('APP_DISPLAY_TIMEZONE', 'Asia/Manila'),

    /* HMAC key for blind indexes. MUST be the same on cloud and on-site servers. */
    'blind_index_key' => env('EMS_BLIND_INDEX_KEY'),

    /*
    | Folder holding Ed25519 private keys (one file per key: <purpose>-<kid>.key).
    | The cloud holds the `ticket` key. On-site servers hold only `walkin` and
    | `bundle` keys. Never commit or copy the ticket key to on-site machines.
    */
    'keys_path' => env('EMS_KEYS_PATH', storage_path('keys')),

    'events' => [ // defaults for new events (setting)
        'default_reentry_policy' => 'none',
        'default_duplicate_window_seconds' => 10,
        'default_device_lease_hours' => 12,
    ],

    'registration' => [
        'default_consent_text' => 'I consent to the collection and processing of my personal data by the organizers for event registration, ticketing and venue security, in accordance with the Data Privacy Act of 2012 (RA 10173). Data is kept only as long as necessary.', // (setting)
    ],

    // Anti-abuse limits for the public pages. Mobile networks and church Wi-Fi put thousands of people behind a few
    // IP addresses, so the per-IP limits are generous; the per-number limits stop one person from repeating.
    'limits' => [
        'registration_per_ip' => (int) env('EMS_LIMIT_REGISTRATION_PER_IP', 300),      // per minute
        'registration_per_phone' => (int) env('EMS_LIMIT_REGISTRATION_PER_PHONE', 5),  // per minute, leader's mobile
        'resend_per_ip' => (int) env('EMS_LIMIT_RESEND_PER_IP', 60),                   // per minute
        'resend_per_contact' => (int) env('EMS_LIMIT_RESEND_PER_CONTACT', 3),          // per minute, phone or email
        'device_api_per_key' => (int) env('EMS_LIMIT_DEVICE_API_PER_KEY', 600),        // per minute, per phone
        'device_api_per_ip' => (int) env('EMS_LIMIT_DEVICE_API_PER_IP', 6000),         // per minute: all phones behind one venue Wi-Fi
    ],

    'sms' => [
        'ticket_template' => 'KOJC: Your ticket for {event}. Code {code}. Show this QR at the gate: {url}', // (setting)
    ],

    'kiosk' => [ // default thermal printer (setting)
        'printer_host' => env('EMS_KIOSK_PRINTER_HOST'),
        'printer_port' => (int) env('EMS_KIOSK_PRINTER_PORT', 9100),
    ],

    /*
    | Reverse proxies whose X-Forwarded-* headers are trusted (comma-separated IPs/CIDRs).
    | Dev LAN mode uses the Docker network (172.16.0.0/12). Leave empty when PHP is
    | reached directly (php-fpm behind nginx via FastCGI needs nothing here).
    */
    // Online demo through Cloudflare (cloudflare/README.md): file holding the gateway Worker's key.
    'cloudflare_gateway_key_file' => env('EMS_CLOUDFLARE_GATEWAY_KEY_FILE', base_path('../.local/cloudflare-demo/gateway-key')),

    // Use the built assets even while the Vite dev server runs (second copies of the app on the same files).
    'ignore_vite_hot' => (bool) env('EMS_IGNORE_VITE_HOT', false),

    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    'tickets' => [
        // Tickets stay valid this many hours after the event ends.
        'expiry_grace_hours' => (int) env('EMS_TICKET_EXPIRY_GRACE_HOURS', 6),
    ],

    'devices' => [
        'enrollment_ttl_minutes' => (int) env('EMS_ENROLLMENT_TTL_MINUTES', 30),
        'enrollment_max_failures' => 5,
        'credential_days' => (int) env('EMS_DEVICE_CREDENTIAL_DAYS', 30),
        // A phone that connects gets a new key this many days before its key expires, without anyone pressing a button.
        'renew_before_days' => (int) env('EMS_DEVICE_RENEW_BEFORE_DAYS', 7),
        // "Renew key" lets a phone whose key already expired get a new one during this many days.
        'renewal_window_days' => (int) env('EMS_DEVICE_RENEWAL_WINDOW_DAYS', 14),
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

<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * System-wide settings editable in Configuration → System settings.
 *
 * Each setting is stored in the `settings` table (event_id = NULL) and, on every
 * request, overrides the matching config value — so the rest of the code keeps
 * reading config('...') and picks up changes immediately. Defaults come from
 * config/*.php / .env. Secrets (API keys, APP_KEY, sync secret) are NOT here:
 * they stay in .env.
 *
 * Settings are per server: the cloud and each on-site server keep their own.
 */
final class SystemSettings
{
    private const CACHE_KEY = 'ems.system_settings';

    /** key => [config path, group, label, type, rules, help, options?] */
    public static function definitions(): array
    {
        return [
            'organization_name' => ['ems.organization_name', 'General', 'Organization name', 'text', ['required', 'string', 'max:120'],
                'Shown on public registration pages and tickets.'],
            'display_timezone' => ['ems.display_timezone', 'General', 'Display timezone', 'select', ['required', 'timezone'],
                'Times are stored in UTC and shown in this timezone.', ['Asia/Manila', 'Asia/Singapore', 'Asia/Tokyo', 'UTC']],

            'default_reentry_policy' => ['ems.events.default_reentry_policy', 'New event defaults', 'Re-entry policy', 'select', ['required', 'in:none,exit_scan_required,unlimited'],
                'Pre-filled when creating an event.', ['none', 'exit_scan_required', 'unlimited']],
            'default_duplicate_window_seconds' => ['ems.events.default_duplicate_window_seconds', 'New event defaults', 'Duplicate window (seconds)', 'number', ['required', 'integer', 'min:0', 'max:3600'],
                'How long a phone ignores the same code read twice by the camera.'],
            'default_device_lease_hours' => ['ems.events.default_device_lease_hours', 'New event defaults', 'Offline device lease (hours)', 'number', ['required', 'integer', 'min:1', 'max:168'],
                'A phone that cannot reconnect stops scanning after this long.'],

            'default_consent_text' => ['ems.registration.default_consent_text', 'Registration & tickets', 'Default privacy notice (RA 10173)', 'textarea', ['required', 'string', 'max:5000'],
                'Used for new registration forms. Each event can still change its own.'],
            'ticket_expiry_grace_hours' => ['ems.tickets.expiry_grace_hours', 'Registration & tickets', 'Ticket valid after event end (hours)', 'number', ['required', 'integer', 'min:0', 'max:168'],
                'Applies to tickets issued from now on.'],

            'sms_driver' => ['services.sms.driver', 'SMS & messages', 'SMS provider', 'select', ['required', 'in:log,semaphore'],
                '"log" writes messages to the server log instead of sending (development / on-site).', ['log', 'semaphore']],
            'sms_sender_name' => ['services.semaphore.sender_name', 'SMS & messages', 'SMS sender name', 'text', ['required', 'string', 'max:11'],
                'Must be a sender name approved by Semaphore (max 11 characters). The API key stays in .env.'],
            'sms_ticket_template' => ['ems.sms.ticket_template', 'SMS & messages', 'Ticket SMS text', 'textarea', ['required', 'string', 'max:300', 'regex:/\{url\}/'],
                'Placeholders: {name} {event} {code} {url}. Must contain {url}.'],

            'enrollment_ttl_minutes' => ['ems.devices.enrollment_ttl_minutes', 'Scanner devices', 'Pairing code valid for (minutes)', 'number', ['required', 'integer', 'min:5', 'max:1440'], null],
            'enrollment_max_failures' => ['ems.devices.enrollment_max_failures', 'Scanner devices', 'Wrong pairing attempts before lock', 'number', ['required', 'integer', 'min:1', 'max:20'], null],
            'device_credential_days' => ['ems.devices.credential_days', 'Scanner devices', 'Device credential lifetime (days)', 'number', ['required', 'integer', 'min:1', 'max:365'],
                'After this the phone must be re-enrolled.'],
            'device_stale_after_minutes' => ['ems.devices.stale_after_minutes', 'Scanner devices', 'Flag phone offline after (minutes)', 'number', ['required', 'integer', 'min:1', 'max:240'], null],
            'device_low_battery_percent' => ['ems.devices.low_battery_percent', 'Scanner devices', 'Low battery warning (%)', 'number', ['required', 'integer', 'min:1', 'max:90'], null],

            'kiosk_printer_host' => ['ems.kiosk.printer_host', 'Walk-in kiosk', 'Thermal printer IP / host', 'text', ['nullable', 'string', 'max:100'],
                'ESC/POS network printer (raw TCP). Leave empty to print PDFs from the browser.'],
            'kiosk_printer_port' => ['ems.kiosk.printer_port', 'Walk-in kiosk', 'Thermal printer port', 'number', ['required', 'integer', 'between:1,65535'], 'Usually 9100.'],
        ];
    }

    /** Apply stored values over config (called on every boot; cached). */
    public static function apply(): void
    {
        try {
            $values = Cache::rememberForever(self::CACHE_KEY, function () {
                return Schema::hasTable('settings')
                    ? Setting::whereNull('event_id')->pluck('value', 'key')->all()
                    : [];
            });
        } catch (Throwable) {
            return; // database not ready (fresh install, migrations) — keep config defaults
        }
        foreach (self::definitions() as $key => [$path]) {
            if (array_key_exists($key, $values)) {
                config([$path => $values[$key]]);
            }
        }
    }

    /** Current effective values (stored or default). */
    public static function current(): array
    {
        $out = [];
        foreach (self::definitions() as $key => [$path]) {
            $out[$key] = config($path);
        }

        return $out;
    }

    public static function save(array $values, ?string $userId): array
    {
        $changed = [];
        $before = self::current();
        foreach (self::definitions() as $key => [$path, , , $type]) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $value = $type === 'number' ? (int) $values[$key] : $values[$key];
            if ($before[$key] === $value) {
                continue;
            }
            Setting::updateOrCreate(['event_id' => null, 'key' => $key], ['value' => $value, 'updated_by' => $userId]);
            config([$path => $value]);
            $changed[$key] = ['from' => $before[$key], 'to' => $value];
        }
        Cache::forget(self::CACHE_KEY);

        return $changed;
    }

    public static function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}

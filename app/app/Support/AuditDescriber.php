<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventGate;
use App\Models\FormTemplate;
use App\Models\Gate;
use App\Models\Registration;
use App\Models\ScannerDevice;
use App\Models\SeatGroup;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueGate;
use App\Models\VenueZone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns audit entries into plain text for the Audit log page: a sentence for the action, a readable subject
 * (ticket code, reference, gate, zone…) and "Field: old → new" lines with ids replaced by names.
 * Display only; the stored entries are not changed.
 */
final class AuditDescriber
{
    /** subject_type / referenced model => [model class, label] */
    private const MODELS = [
        'Event' => [Event::class, 'name'],
        'EventGate' => [EventGate::class, 'code_name'],
        'Gate' => [Gate::class, 'code_name'],
        'VenueGate' => [VenueGate::class, 'code_name'],
        'Venue' => [Venue::class, 'name'],
        'VenueZone' => [VenueZone::class, 'code_name'],
        'SeatGroup' => [SeatGroup::class, 'code_name'],
        'Ticket' => [Ticket::class, 'short_code'],
        'Registration' => [Registration::class, 'reference_code'],
        'User' => [User::class, 'name'],
        'ScannerDevice' => [ScannerDevice::class, 'name'],
        'FormTemplate' => [FormTemplate::class, 'name'],
    ];

    /** id fields => the model they point to */
    private const ID_FIELDS = [
        'seat_group_id' => 'SeatGroup',
        'from_seat_group_id' => 'SeatGroup',
        'to_seat_group_id' => 'SeatGroup',
        'assigned_gate_id' => 'EventGate',
        'event_gate_id' => 'EventGate',
        'gate_id' => 'AnyGate', // the gate list (Gate) or an event's gate (EventGate: device entries)
        'event_id' => 'Event',
        'venue_id' => 'Venue',
        'zone_id' => 'VenueZone',
        'venue_zone_id' => 'VenueZone',
        'user_id' => 'User',
        'override_by' => 'User',
        'staff_user_id' => 'User',
        'device_id' => 'ScannerDevice',
        'form_template_id' => 'FormTemplate',
    ];

    private const LABELS = [
        'seat_group_id' => 'Zone',
        'from_seat_group_id' => 'From zone',
        'to_seat_group_id' => 'To zone',
        'assigned_gate_id' => 'Gate',
        'event_gate_id' => 'Gate',
        'gate_id' => 'Gate',
        'event_id' => 'Event',
        'venue_id' => 'Venue',
        'zone_id' => 'Zone',
        'venue_zone_id' => 'Zone',
        'user_id' => 'User',
        'override_by' => 'Approved by',
        'staff_user_id' => 'Staff',
        'ip_address' => 'IP address',
        'remember_me' => 'Remember me',
        'leader_attendee_id' => 'Group ticket holder',
        'device_id' => 'Device',
        'form_template_id' => 'Form template',
        'allow_walkin' => 'Walk-ins',
        'allow_online' => 'Online registration',
        'starts_at' => 'Starts',
        'ends_at' => 'Ends',
        'registration_opens_at' => 'Registration opens',
        'registration_closes_at' => 'Registration closes',
        'seat_numbering' => 'Seat numbering',
        'gate_code' => 'Gate code',
        'renewal_allowed_until' => 'May renew until',
        'tickets' => 'Tickets',
        'format' => 'Printed as',
        'poster' => 'Poster',
    ];

    /** Actions whose generic wording ("Ticket seat group changed") reads poorly. */
    private const ACTIONS = [
        'auth.login' => 'Signed in',
        'auth.login_failed' => 'Failed sign-in',
        'auth.lockout' => 'Locked out after too many failed sign-ins',
        'auth.logout' => 'Signed out',
        'auth.password_reset' => 'Reset their password',
        'pii.viewed' => 'Viewed personal details',
        'pii.selfie_viewed' => 'Viewed a registration selfie',
        'ticket.seat_group_changed' => 'Moved ticket to another zone',
        'tickets.gate_changed' => 'Changed the gate on tickets',
        'ticket.printed' => 'Printed ticket',
        'tickets.batch_printed' => 'Printed a batch of tickets',
        'ticket.reissued' => 'Reissued ticket (new QR code)',
        'ticket.resent' => 'Resent ticket to the attendee',
        'user.scanner_pin_set' => 'Set the scanner override PIN',
        'user.roles_changed' => 'Changed user roles',
        'event.form_template_applied' => 'Applied a form template to the event',
        'event.poster_uploaded' => 'Uploaded the event poster',
        'event.poster_removed' => 'Removed the event poster',
        'device.enroll_failed' => 'Device enrollment failed',
        'device.invitation_created' => 'Created a device pairing code',
        'device.invitation_revoked' => 'Revoked a device pairing code',
        'device.force_sync_requested' => 'Asked the device to resync',
        'device.rotation_requested' => 'Asked the device to rotate its key',
        'device.renewal_allowed' => 'Allowed the device to renew its expired key',
        'device.credential_rotated' => 'Device renewed its key',
        'sync.exported_api' => 'Sync bundle sent to the other server',
        'sync.imported_api' => 'Sync bundle received from the other server',
        'import.report_downloaded' => 'Downloaded an import report',
        'walkin.registered' => 'Registered a walk-in',
        'waitlist.promoted' => 'Promoted from the waitlist',
        'venue_seats.added' => 'Added seats',
        'venue_gate.unassigned' => 'Removed a gate from the venue',
        'registration.leader_changed' => 'Group ticket passed to another member',
    ];

    /** Verbs at the end of an action, so "gate.disabled" reads "Gate disabled". */
    private const VERBS = ['created', 'updated', 'deleted', 'enabled', 'disabled', 'approved', 'rejected', 'cancelled',
        'waitlisted', 'exported', 'imported', 'uploaded', 'committed', 'reassigned', 'enrolled', 'revoked', 'suspended', 'activated'];

    /** @var array<string, array<string, string>> type => id => label */
    private array $names = [];

    /**
     * @param  Collection<int, AuditLog>  $logs
     * @return array<string, array{summary: string, subject: ?string, changes: list<array{label: string, from: ?string, to: ?string}>}>
     */
    public function describe(Collection $logs): array
    {
        $this->loadNames($logs);
        $out = [];
        foreach ($logs as $log) {
            // Before "Rotate key" and "Renew expired key" were separate, renewals were logged as rotation_requested.
            $action = $log->action === 'device.rotation_requested' && array_key_exists('renewal_allowed_until', (array) ($log->new_values ?? []))
                ? 'device.renewal_allowed' : $log->action;
            $out[$log->id] = [
                'summary' => $this->summary($action),
                'subject' => $this->subject($log),
                'changes' => $this->changes((array) ($log->old_values ?? []), (array) ($log->new_values ?? [])),
            ];
        }

        return $out;
    }

    public function summary(string $action): string
    {
        if (isset(self::ACTIONS[$action])) {
            return self::ACTIONS[$action];
        }
        $parts = explode('.', $action);
        $words = str_replace('_', ' ', implode(' ', $parts));

        return Str::ucfirst($words);
    }

    private function subject(AuditLog $log): ?string
    {
        if (! $log->subject_type) {
            return null;
        }
        $type = Str::headline($log->subject_type);
        $name = $log->subject_id ? ($this->names[$log->subject_type][$log->subject_id] ?? null) : null;

        if ($name !== null) {
            return "{$type} {$name}";
        }
        if (! $log->subject_id) {
            return $type;
        }
        // Only a type we look up by name can be known to be deleted; other records just show a short id.
        $short = "{$type} …".substr($log->subject_id, -6);

        return isset(self::MODELS[$log->subject_type]) ? "{$short} (deleted)" : $short;
    }

    /** @return list<array{label: string, from: ?string, to: ?string}> */
    private function changes(array $old, array $new): array
    {
        $rows = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            $rows[] = [
                'label' => self::LABELS[$key] ?? Str::ucfirst(str_replace('_', ' ', (string) $key)),
                'from' => array_key_exists($key, $old) ? $this->value($key, $old[$key]) : null,
                'to' => array_key_exists($key, $new) ? $this->value($key, $new[$key]) : null,
            ];
        }

        return $rows;
    }

    private function value(string $key, mixed $v): string
    {
        if ($v === null || $v === '' || $v === []) {
            return '(none)';
        }
        if ($v === '[redacted]') {
            return '(hidden)';
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (isset(self::ID_FIELDS[$key]) && is_string($v)) {
            $type = self::ID_FIELDS[$key];
            $name = $type === 'AnyGate' ? ($this->names['EventGate'][$v] ?? $this->names['Gate'][$v] ?? null) : ($this->names[$type][$v] ?? null);

            return $name ?? '…'.substr($v, -6).' (deleted)';
        }
        if ($key === 'poster') {
            return 'image uploaded';
        }
        if (is_int($v) || is_float($v)) {
            return number_format($v);
        }
        if (is_array($v)) {
            return array_is_list($v)
                ? implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v))
                : implode(', ', array_map(fn ($k, $x) => Str::ucfirst(str_replace('_', ' ', (string) $k)).': '.(is_scalar($x) ? $x : json_encode($x)), array_keys($v), $v));
        }
        $s = (string) $v;
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $s)) {
            try {
                return CarbonImmutable::parse($s)->setTimezone(config('ems.display_timezone'))->format('M j, Y g:i A');
            } catch (\Throwable) {
                return $s;
            }
        }

        return preg_match('/^[a-z]+(_[a-z]+)+$/', $s) ? str_replace('_', ' ', $s) : $s; // registration_open -> registration open
    }

    /** One query per referenced model for the whole page. */
    private function loadNames(Collection $logs): void
    {
        $ids = [];
        foreach ($logs as $log) {
            if ($log->subject_type && $log->subject_id) {
                $ids[$log->subject_type][] = $log->subject_id;
            }
            foreach ([(array) ($log->old_values ?? []), (array) ($log->new_values ?? [])] as $values) {
                foreach ($values as $k => $v) {
                    if (isset(self::ID_FIELDS[$k]) && is_string($v)) {
                        $ids[self::ID_FIELDS[$k]][] = $v;
                    }
                }
            }
        }
        if (isset($ids['AnyGate'])) {
            $ids['Gate'] = [...($ids['Gate'] ?? []), ...$ids['AnyGate']];
            $ids['EventGate'] = [...($ids['EventGate'] ?? []), ...$ids['AnyGate']];
        }
        foreach ($ids as $type => $list) {
            if (! isset(self::MODELS[$type])) {
                continue;
            }
            [$class, $label] = self::MODELS[$type];
            $this->names[$type] = $class::query()->withoutGlobalScopes()->whereIn('id', array_unique($list))->get()
                ->mapWithKeys(fn (Model $m) => [$m->getKey() => $this->label($m, $label)])->all();
        }
    }

    private function label(Model $m, string $field): string
    {
        if ($field !== 'code_name') {
            return (string) $m->getAttribute($field);
        }
        $code = $m->getAttribute('gate_code') ?? $m->getAttribute('code');
        $name = (string) $m->getAttribute('name');

        return $code && $code !== $name ? "{$code} – {$name}" : $name;
    }
}

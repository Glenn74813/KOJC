<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    private const REDACT = ['password', 'remember_token', 'scanner_pin_hash', 'scanner_pin_salt', 'token_hash', 'phone', 'email', 'custom_fields'];

    public function log(
        string $action,
        ?Model $subject = null,
        array $old = [],
        array $new = [],
        ?string $reason = null,
        ?string $eventId = null,
        ?string $deviceId = null,
        ?string $userId = null,
    ): AuditLog {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::create([
            'user_id' => $userId ?? auth()->id(),
            'device_id' => $deviceId,
            'event_id' => $eventId ?? ($subject?->getAttribute('event_id')),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'old_values' => $this->clean($old) ?: null,
            'new_values' => $this->clean($new) ?: null,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            'origin' => config('ems.origin'),
            'created_at' => now(),
        ]);
    }

    /** Update a model and log only the fields that actually changed. */
    public function update(Model $model, array $data, string $action, ?string $reason = null): Model
    {
        $before = $model->getAttributes();
        $model->fill($data)->save();
        $changes = $model->getChanges();
        unset($changes['updated_at'], $changes['row_version']);
        if ($changes) {
            $this->log($action, $model, array_intersect_key($before, $changes), $changes, $reason);
        }

        return $model;
    }

    private function clean(array $values): array
    {
        foreach (self::REDACT as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = '[redacted]';
            }
        }

        return $values;
    }
}

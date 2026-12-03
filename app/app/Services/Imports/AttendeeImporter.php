<?php

namespace App\Services\Imports;

use App\Actions\Registration\RegisterAttendees;
use App\Exceptions\CapacityExceeded;
use App\Models\Attendee;
use App\Models\ImportBatch;
use App\Models\SeatGroup;
use App\Support\BlindIndex;
use App\Support\Csv;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * CSV bulk import. Columns (header row required):
 *   first_name, last_name, phone, email, zone_code, group_ref
 * zone_code = the zone to seat the row in (blank = the registration form's zone). Older files may call it
 * seat_group_code; a ticket_type_code column is ignored.
 * Rows sharing a group_ref become one group registration; the first row is the leader.
 * Step 1 validate() writes a downloadable report. Step 2 commit() creates registrations.
 */
class AttendeeImporter
{
    public const COLUMNS = ['first_name', 'last_name', 'phone', 'email', 'zone_code', 'group_ref'];

    public function __construct(private RegisterAttendees $register) {}

    public function validate(ImportBatch $batch): void
    {
        $batch->update(['status' => 'validating']);
        $event = $batch->event;
        $seatGroups = SeatGroup::where('event_id', $event->id)->where('status', 'active')->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [strtoupper($code) => $id]);
        $existing = Attendee::where('event_id', $event->id)->whereNotNull('phone_bidx')
            ->whereHas('registration', fn ($q) => $q->whereNotIn('status', ['cancelled', 'rejected']))
            ->pluck('phone_bidx')->flip();
        $seenPhones = [];
        $report = [];
        $valid = 0;
        $invalid = 0;
        $groupsWithLeader = [];

        try {
            foreach ($this->rows($batch) as $line => $row) {
                $errors = [];
                if ($row === null) {
                    $report[] = [$line, 'invalid', 'Wrong number of columns'];
                    $invalid++;

                    continue;
                }
                $group = trim($row['group_ref'] ?? '');
                $isLeader = $group === '' || ! isset($groupsWithLeader[$group]);
                if (trim($row['first_name'] ?? '') === '') {
                    $errors[] = 'first_name is required';
                }
                if (trim($row['last_name'] ?? '') === '') {
                    $errors[] = 'last_name is required';
                }
                $phone = trim($row['phone'] ?? '');
                if ($phone === '' && $isLeader) {
                    $errors[] = 'phone is required for individuals and group leaders';
                } elseif ($phone !== '') {
                    $normalized = PhoneNumber::normalize($phone);
                    if (! $normalized) {
                        $errors[] = "invalid PH mobile number '{$phone}'";
                    } elseif (isset($seenPhones[$normalized])) {
                        $errors[] = "duplicate phone in file (line {$seenPhones[$normalized]})";
                    } elseif (isset($existing[BlindIndex::phone($normalized)])) {
                        $errors[] = 'phone already registered for this event';
                    } else {
                        $seenPhones[$normalized] = $line;
                    }
                }
                $email = trim($row['email'] ?? '');
                if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "invalid email '{$email}'";
                }
                $sg = self::zoneCode($row);
                if ($sg !== '' && ! isset($seatGroups[$sg])) {
                    $errors[] = "unknown zone_code '{$sg}'";
                }
                if ($errors) {
                    $invalid++;
                } else {
                    $valid++;
                    if ($group !== '') {
                        $groupsWithLeader[$group] = true;
                    }
                }
                $report[] = [$line, $errors ? 'invalid' : 'valid', implode('; ', $errors)];
            }
        } catch (Throwable $e) {
            $batch->update(['status' => 'failed', 'error' => $e->getMessage()]);

            return;
        }

        $reportPath = "imports/{$batch->id}-report.csv";
        Storage::put($reportPath, $this->toCsv([['line', 'result', 'errors'], ...$report]));
        $batch->update([
            'status' => 'validated', 'total_rows' => $valid + $invalid, 'valid_rows' => $valid, 'invalid_rows' => $invalid, 'report_path' => $reportPath,
        ]);
    }

    /** Commits valid rows only. Invalid rows (per the report) are skipped. */
    public function commit(ImportBatch $batch): void
    {
        $batch->update(['status' => 'committing']);
        $event = $batch->event;
        $form = $event->forms()->first();
        $invalidLines = collect(array_map('str_getcsv', explode("\n", trim(Storage::get($batch->report_path)))))
            ->skip(1)->filter(fn ($r) => ($r[1] ?? '') === 'invalid')->pluck(0)->map(fn ($v) => (int) $v)->flip();

        $groups = [];
        foreach ($this->rows($batch) as $line => $row) {
            if ($row === null || isset($invalidLines[$line])) {
                continue;
            }
            $key = trim($row['group_ref'] ?? '') ?: "line-{$line}";
            $groups[$key][] = $row;
        }

        $committed = 0;
        $results = [];
        foreach ($groups as $key => $rows) {
            $leader = array_shift($rows);
            $person = fn ($r) => [
                'first_name' => trim($r['first_name']), 'last_name' => trim($r['last_name']),
                'phone' => trim($r['phone'] ?? '') ?: null, 'email' => trim($r['email'] ?? '') ?: null,
            ];
            $sg = self::zoneCode($leader);
            try {
                $registration = $this->register->handle(
                    $event, $form, ['leader' => $person($leader), 'members' => array_map($person, $rows), 'consent' => true],
                    'import', null, autoApprove: true, importBatchId: $batch->id,
                    seatGroup: $sg !== '' ? SeatGroup::where('event_id', $event->id)->whereRaw('UPPER(code) = ?', [$sg])->first() : null,
                );
                $committed += 1 + count($rows);
                $results[] = [$key, $registration->reference_code, $registration->status, ''];
            } catch (ValidationException|CapacityExceeded|\RuntimeException $e) {
                // one group failing (full zone, zone switched off meanwhile) must not stop the rest of the file
                $results[] = [$key, '', 'failed', $e->getMessage()];
            }
        }

        Storage::put("imports/{$batch->id}-commit.csv", $this->toCsv([['group', 'reference', 'status', 'error'], ...$results]));
        $batch->update(['status' => 'committed', 'committed_rows' => $committed, 'committed_at' => now()]);
    }

    private static function zoneCode(array $row): string
    {
        return strtoupper(trim($row['zone_code'] ?? $row['seat_group_code'] ?? ''));
    }

    /** @return \Generator<int, array<string,string>|null> line number => row */
    private function rows(ImportBatch $batch): \Generator
    {
        $handle = fopen(Storage::path($batch->stored_path), 'r');
        $header = fgetcsv($handle);
        if (! $header) {
            throw new \RuntimeException('The file is empty.');
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $header);
        $missing = array_diff(['first_name', 'last_name', 'phone'], $header);
        if ($missing) {
            throw new \RuntimeException('Missing required columns: '.implode(', ', $missing));
        }
        $line = 1;
        while (($data = fgetcsv($handle)) !== false) {
            $line++;
            if ($data === [null]) {
                continue;
            }
            yield $line => count($data) === count($header) ? array_combine($header, $data) : null;
        }
        fclose($handle);
    }

    private function toCsv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        foreach ($rows as $r) {
            Csv::put($h, $r);
        }
        rewind($h);

        return stream_get_contents($h);
    }
}

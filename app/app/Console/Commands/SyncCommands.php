<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Sync\SyncBundle;
use App\Services\Sync\SyncClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncCommands extends Command
{
    protected $signature = 'ems:sync
        {action : export | import | pull | push}
        {target? : event id/slug (export, pull, push) or bundle file path (import)}
        {--since= : only rows changed since this ISO time (export)}
        {--path= : output file for export (default storage/app/private/sync/<slug>-<time>.kems, encrypted)}';

    protected $description = 'Cloud <-> on-site sync: export/import bundle files, or pull/push over the sync API.';

    public function handle(SyncBundle $sync, AuditLogger $audit): int
    {
        $action = $this->argument('action');
        $run = SyncRun::create([
            'event_id' => null,
            'direction' => in_array($action, ['pull', 'import'], true) ? 'cloud_to_onsite' : 'onsite_to_cloud',
            'mode' => in_array($action, ['pull', 'push'], true) ? 'api' : 'bundle_file',
            'started_at' => now(),
        ]);

        try {
            $result = match ($action) {
                'export' => $this->export($sync),
                'import' => $this->import($sync),
                'pull' => $this->pull($sync),
                'push' => $this->push($sync),
                default => throw new \InvalidArgumentException("Unknown action {$action}"),
            };
            $run->update(['status' => 'completed', 'event_id' => $result['event_id'] ?? null, 'counts' => $result['counts'] ?? null, 'finished_at' => now()]);
            $audit->log("sync.{$action}", null, [], ['counts' => $result['counts'] ?? null], null, $result['event_id'] ?? null);
            foreach ($result['counts'] ?? [] as $table => $n) {
                if ($n) {
                    $this->line(sprintf('  %-28s %d', $table, $n));
                }
            }
            $this->info(ucfirst($action).' completed.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function event(): Event
    {
        $t = (string) $this->argument('target');

        return Event::where('id', $t)->orWhere('slug', $t)->firstOrFail();
    }

    private function export(SyncBundle $sync): array
    {
        $event = $this->event();
        $path = $this->option('path') ?: SyncBundle::tempPath($event->slug);
        $result = $sync->exportToFile($event, $this->option('since'), $path);
        $this->info("Wrote {$path}");

        return ['event_id' => $event->id, 'counts' => $result['counts']];
    }

    private function import(SyncBundle $sync): array
    {
        return $sync->importFile((string) $this->argument('target'));
    }

    /** On-site: download everything for the event from the cloud. */
    private function pull(SyncBundle $sync): array
    {
        $tmp = SyncBundle::tempPath('pull');
        try {
            app(SyncClient::class)->download('/api/sync/v1/events/'.$this->argument('target').'/export', $tmp);

            return $sync->importFile($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** On-site: upload check-ins, walk-ins and device data changed since the last successful push. */
    private function push(SyncBundle $sync): array
    {
        $event = $this->event();
        $cursor = DB::table('sync_cursors')->where(['peer' => 'cloud', 'event_id' => $event->id, 'direction' => 'push'])->value('last_synced_at');
        $startedAt = now()->subSeconds(5);
        $tmp = SyncBundle::tempPath('push');
        try {
            $result = $sync->exportToFile($event, $cursor, $tmp);
            app(SyncClient::class)->upload("/api/sync/v1/events/{$event->id}/import", $tmp);
        } finally {
            @unlink($tmp);
        }
        DB::table('sync_cursors')->updateOrInsert(
            ['peer' => 'cloud', 'event_id' => $event->id, 'direction' => 'push'],
            ['last_synced_at' => $startedAt, 'updated_at' => now(), 'created_at' => now()],
        );
        DB::table('checkin_events')->where('event_id', $event->id)->whereNull('synced_to_cloud_at')
            ->where('received_at', '<=', $startedAt)->update(['synced_to_cloud_at' => now()]);

        return ['event_id' => $event->id, 'counts' => $result['counts']];
    }
}

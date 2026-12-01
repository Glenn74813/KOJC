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
        {--path= : output file for export (default storage/app/sync/<slug>-<time>.json.gz)}';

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
        $bundle = $sync->export($event, $this->option('since'));
        $path = $this->option('path') ?: storage_path('app/sync/'.$event->slug.'-'.now()->format('Ymd-His').'.json.gz');
        @mkdir(dirname($path), 0700, true);
        file_put_contents($path, gzencode(json_encode($bundle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 6));
        $this->info("Wrote {$path}");

        return ['event_id' => $event->id, 'counts' => $bundle['manifest']['counts']];
    }

    private function import(SyncBundle $sync): array
    {
        $path = (string) $this->argument('target');
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }
        $bundle = json_decode(str_ends_with($path, '.gz') ? gzdecode($raw) : $raw, true, 512, JSON_THROW_ON_ERROR);

        return ['event_id' => $bundle['manifest']['event_id'] ?? null, 'counts' => $sync->import($bundle)];
    }

    /** On-site: download everything for the event from the cloud. */
    private function pull(SyncBundle $sync): array
    {
        $eventKey = (string) $this->argument('target');
        $bundle = app(SyncClient::class)->get("/api/sync/v1/events/{$eventKey}/export");

        return ['event_id' => $bundle['manifest']['event_id'], 'counts' => $sync->import($bundle)];
    }

    /** On-site: upload check-ins, walk-ins and device data changed since the last successful push. */
    private function push(SyncBundle $sync): array
    {
        $event = $this->event();
        $cursor = DB::table('sync_cursors')->where(['peer' => 'cloud', 'event_id' => $event->id, 'direction' => 'push'])->value('last_synced_at');
        $startedAt = now()->subSeconds(5);
        $bundle = $sync->export($event, $cursor);
        app(SyncClient::class)->post("/api/sync/v1/events/{$event->id}/import", $bundle);
        DB::table('sync_cursors')->updateOrInsert(
            ['peer' => 'cloud', 'event_id' => $event->id, 'direction' => 'push'],
            ['last_synced_at' => $startedAt, 'updated_at' => now(), 'created_at' => now()],
        );
        DB::table('checkin_events')->where('event_id', $event->id)->whereNull('synced_to_cloud_at')
            ->where('received_at', '<=', $startedAt)->update(['synced_to_cloud_at' => now()]);

        return ['event_id' => $event->id, 'counts' => $bundle['manifest']['counts']];
    }
}

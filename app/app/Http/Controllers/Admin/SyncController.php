<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Sync\SyncBundle;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Throwable;

/** Browser-based bundle export/import (the same thing `php artisan ems:sync` does). */
class SyncController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('sync.manage'), 403);

        return Inertia::render('sync/index', [
            'origin' => config('ems.origin'),
            'cloudUrl' => config('ems.sync.cloud_url'),
            'configured' => (bool) config('ems.sync.secret'),
            'events' => Event::orderByDesc('starts_at')->get(['id', 'name', 'slug']),
            'runs' => SyncRun::latest('started_at')->limit(30)->get(),
        ]);
    }

    public function export(Request $request, Event $event, SyncBundle $sync, AuditLogger $audit)
    {
        abort_unless($request->user()->can('sync.manage'), 403);
        $bundle = $sync->export($event, $request->query('since'));
        SyncRun::create(['event_id' => $event->id, 'direction' => config('ems.origin') === 'cloud' ? 'cloud_to_onsite' : 'onsite_to_cloud',
            'mode' => 'bundle_file', 'status' => 'completed', 'counts' => $bundle['manifest']['counts'], 'checksum' => $bundle['manifest']['sha256'],
            'initiated_by' => $request->user()->id, 'started_at' => now(), 'finished_at' => now()]);
        $audit->log('sync.exported', $event, [], ['counts' => $bundle['manifest']['counts']], null, $event->id);

        return response()->streamDownload(
            fn () => print (gzencode(json_encode($bundle, JSON_UNESCAPED_SLASHES), 6)),
            "{$event->slug}-".config('ems.origin').'-'.now()->format('Ymd-His').'.json.gz',
            ['Content-Type' => 'application/gzip'],
        );
    }

    public function import(Request $request, SyncBundle $sync, AuditLogger $audit)
    {
        abort_unless($request->user()->can('sync.manage'), 403);
        $file = $request->validate(['file' => ['required', 'file', 'max:512000']])['file'];
        $raw = file_get_contents($file->getRealPath());
        $run = SyncRun::create(['direction' => config('ems.origin') === 'cloud' ? 'onsite_to_cloud' : 'cloud_to_onsite', 'mode' => 'bundle_file',
            'initiated_by' => $request->user()->id, 'started_at' => now()]);
        try {
            $decoded = @gzdecode($raw);
            $bundle = json_decode($decoded !== false ? $decoded : $raw, true, 512, JSON_THROW_ON_ERROR);
            $counts = $sync->import($bundle);
            $run->update(['status' => 'completed', 'event_id' => $bundle['manifest']['event_id'] ?? null, 'counts' => $counts, 'finished_at' => now()]);
            $audit->log('sync.imported', null, [], ['counts' => $counts], null, $bundle['manifest']['event_id'] ?? null);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);

            return back()->with('error', 'Import failed: '.$e->getMessage());
        }

        return back()->with('success', 'Imported: '.collect($counts)->filter()->map(fn ($n, $t) => "{$t} {$n}")->implode(', '));
    }
}

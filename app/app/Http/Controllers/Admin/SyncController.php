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
        // Streamed to a temp file (memory stays flat for 100k+ attendees), then downloaded and deleted.
        $result = $sync->exportToFile($event, $request->query('since'), SyncBundle::tempPath('export'));
        SyncRun::create(['event_id' => $event->id, 'direction' => config('ems.origin') === 'cloud' ? 'cloud_to_onsite' : 'onsite_to_cloud',
            'mode' => 'bundle_file', 'status' => 'completed', 'counts' => $result['counts'], 'checksum' => $result['sha256'],
            'initiated_by' => $request->user()->id, 'started_at' => now(), 'finished_at' => now()]);
        $audit->log('sync.exported', $event, [], ['counts' => $result['counts']], null, $event->id);

        return response()->download(
            $result['path'],
            "{$event->slug}-".config('ems.origin').'-'.now()->format('Ymd-His').'.kems',
            ['Content-Type' => 'application/octet-stream'],
        )->deleteFileAfterSend();
    }

    public function import(Request $request, SyncBundle $sync, AuditLogger $audit)
    {
        abort_unless($request->user()->can('sync.manage'), 403);
        $file = $request->validate(['file' => ['required', 'file', 'max:1048576']])['file'];
        $run = SyncRun::create(['direction' => config('ems.origin') === 'cloud' ? 'onsite_to_cloud' : 'cloud_to_onsite', 'mode' => 'bundle_file',
            'initiated_by' => $request->user()->id, 'started_at' => now()]);
        try {
            $result = $sync->importFile($file->getRealPath());
            $run->update(['status' => 'completed', 'event_id' => $result['event_id'], 'counts' => $result['counts'], 'finished_at' => now()]);
            $audit->log('sync.imported', null, [], ['counts' => $result['counts']], null, $result['event_id']);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);

            return back()->with('error', 'Import failed: '.$e->getMessage());
        }

        $changed = collect($result['counts'])->filter()->map(fn ($n, $t) => "{$t} {$n}")->implode(', ');

        return back()->with('success', 'Imported: '.($changed ?: 'nothing new'));
    }
}

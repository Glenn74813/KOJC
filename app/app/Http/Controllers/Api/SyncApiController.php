<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Sync\SyncBundle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class SyncApiController extends Controller
{
    public function export(Request $request, Event $event, SyncBundle $sync, AuditLogger $audit): JsonResponse
    {
        $bundle = $sync->export($event, $request->query('since'));
        $audit->log('sync.exported_api', $event, [], ['counts' => $bundle['manifest']['counts']], null, $event->id);

        return response()->json($bundle);
    }

    public function import(Request $request, Event $event, SyncBundle $sync, AuditLogger $audit): JsonResponse
    {
        $run = SyncRun::create(['event_id' => $event->id, 'direction' => 'onsite_to_cloud', 'mode' => 'api', 'started_at' => now()]);
        try {
            $counts = $sync->import($request->json()->all());
            $run->update(['status' => 'completed', 'counts' => $counts, 'finished_at' => now()]);
            $audit->log('sync.imported_api', $event, [], ['counts' => $counts], null, $event->id);

            return response()->json(['status' => 'ok', 'counts' => $counts]);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }
    }
}

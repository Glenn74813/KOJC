<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\SyncRun;
use App\Services\AuditLogger;
use App\Services\Sync\SyncBundle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class SyncApiController extends Controller
{
    public function export(Request $request, Event $event, SyncBundle $sync, AuditLogger $audit): BinaryFileResponse
    {
        $result = $sync->exportToFile($event, $request->query('since'), SyncBundle::tempPath('api-export'));
        $audit->log('sync.exported_api', $event, [], ['counts' => $result['counts']], null, $event->id);

        return response()->download($result['path'], "{$event->slug}.kems", ['Content-Type' => 'application/octet-stream'])->deleteFileAfterSend();
    }

    public function import(Request $request, Event $event, SyncBundle $sync, AuditLogger $audit): JsonResponse
    {
        $run = SyncRun::create(['event_id' => $event->id, 'direction' => 'onsite_to_cloud', 'mode' => 'api', 'started_at' => now()]);
        $tmp = SyncBundle::tempPath('api-import');
        try {
            $in = $request->getContent(true);
            $out = fopen($tmp, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            $result = $sync->importFile($tmp);
            $run->update(['status' => 'completed', 'counts' => $result['counts'], 'finished_at' => now()]);
            $audit->log('sync.imported_api', $event, [], ['counts' => $result['counts']], null, $event->id);

            return response()->json(['status' => 'ok', 'counts' => $result['counts']]);
        } catch (Throwable $e) {
            $run->update(['status' => 'failed', 'error' => $e->getMessage(), 'finished_at' => now()]);

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        } finally {
            @unlink($tmp);
        }
    }
}

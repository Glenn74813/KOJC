<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessImport;
use App\Models\Event;
use App\Models\ImportBatch;
use App\Services\AuditLogger;
use App\Services\Imports\AttendeeImporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ImportController extends Controller
{
    public function index(Request $request, Event $event)
    {
        abort_unless($request->user()->can('imports.manage'), 403);

        return Inertia::render('events/imports', [
            'event' => $event->only(['id', 'name', 'slug']),
            'batches' => ImportBatch::where('event_id', $event->id)->latest()->get(),
            'columns' => AttendeeImporter::COLUMNS,
            'seatGroups' => $event->seatGroups()->pluck('code'),
            'ticketTypes' => $event->ticketTypes()->pluck('code'),
        ]);
    }

    public function store(Request $request, Event $event, AuditLogger $audit)
    {
        abort_unless($request->user()->can('imports.manage'), 403);
        $file = $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:51200']])['file'];
        $batch = ImportBatch::create([
            'event_id' => $event->id,
            'uploaded_by' => $request->user()->id,
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => $file->store('imports'),
        ]);
        $audit->log('import.uploaded', $batch, [], ['file' => $batch->original_filename], null, $event->id);
        ProcessImport::dispatch($batch->id, 'validate');

        return back()->with('success', 'File uploaded. Validation is running — refresh in a moment.');
    }

    public function commit(Request $request, Event $event, ImportBatch $batch, AuditLogger $audit)
    {
        abort_unless($request->user()->can('imports.manage') && $batch->event_id === $event->id, 403);
        abort_unless($batch->status === 'validated' && $batch->valid_rows > 0, 422, 'Nothing to import.');
        $audit->log('import.committed', $batch, [], ['valid_rows' => $batch->valid_rows], null, $event->id);
        ProcessImport::dispatch($batch->id, 'commit');

        return back()->with('success', 'Import started. Valid rows are being registered and ticketed.');
    }

    public function report(Request $request, Event $event, ImportBatch $batch, AuditLogger $audit)
    {
        abort_unless($request->user()->can('imports.manage') && $batch->event_id === $event->id && $batch->report_path, 403);
        $audit->log('import.report_downloaded', $batch, [], [], null, $event->id);
        $which = $request->query('which') === 'commit' ? "imports/{$batch->id}-commit.csv" : $batch->report_path;

        return Storage::download($which, pathinfo($batch->original_filename, PATHINFO_FILENAME)."-{$request->query('which', 'validation')}.csv");
    }

    public function template()
    {
        return response()->streamDownload(function () {
            echo implode(',', AttendeeImporter::COLUMNS)."\n";
            echo "Juan,Dela Cruz,09171234567,juan@example.com,GA,REG,\n";
            echo "Maria,Santos,09181234567,,UB,REG,FAMILY-1\n";
            echo "Pedro,Santos,,,UB,REG,FAMILY-1\n";
        }, 'attendee-import-template.csv', ['Content-Type' => 'text/csv']);
    }
}

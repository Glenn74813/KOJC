<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Imports\AttendeeImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProcessImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public function __construct(public string $batchId, public string $step) {}

    public function handle(AttendeeImporter $importer): void
    {
        $batch = ImportBatch::findOrFail($this->batchId);
        $this->step === 'commit' ? $importer->commit($batch) : $importer->validate($batch);
    }
}

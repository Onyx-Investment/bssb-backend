<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class StageImportBatch implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;
    public int $tries = 1;

    public function __construct(public int $batchId)
    {
        $this->onQueue('imports');
    }

    public function handle(ImportService $service): void
    {
        $service->stage(ImportBatch::findOrFail($this->batchId));
    }

    public function failed(Throwable $e): void
    {
        ImportBatch::whereKey($this->batchId)->update(['status' => 'failed', 'failure_message' => $e->getMessage()]);
    }
}

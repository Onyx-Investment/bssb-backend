<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ValidateImportRows implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;
    public int $tries = 2;

    public function __construct(public int $batchId, public int $fromId, public int $toId)
    {
        $this->onQueue('imports');
    }

    public function handle(ImportService $service): void
    {
        $service->validateRange(ImportBatch::findOrFail($this->batchId), $this->fromId, $this->toId);
    }

    public function failed(Throwable $e): void
    {
        ImportBatch::whereKey($this->batchId)->update(['status' => 'failed', 'failure_message' => $e->getMessage()]);
    }
}

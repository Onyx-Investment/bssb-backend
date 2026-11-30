<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CommitImportBatch implements ShouldQueue
{
    use Queueable;

    /** One slice of about 2,000 rows takes well under a minute, so this stays inside the queue's retry_after. */
    public int $timeout = 600;
    public int $tries = 1;

    public function __construct(public int $batchId)
    {
        $this->onQueue('imports');
    }

    public function handle(ImportService $service): void
    {
        $batch = ImportBatch::findOrFail($this->batchId);
        if ($batch->status !== 'committing') {
            return;
        }
        if ($service->commitSlice($batch) > 0) {
            self::dispatch($batch->id);

            return;
        }
        $service->finishCommit($batch);
    }

    public function failed(Throwable $e): void
    {
        // Rows already committed keep their student_id, so the batch can be re-committed safely.
        ImportBatch::whereKey($this->batchId)->update(['status' => 'validated', 'failure_message' => 'Commit failed: '.$e->getMessage()]);
    }
}

<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendClaimInvitations;
use App\Models\ImportBatch;
use App\Models\ImportMapping;
use App\Models\ImportRow;
use App\Models\JambRecord;
use App\Models\SsceRecord;
use App\Models\Student;
use App\Services\Import\ImportService;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ImportController extends Controller
{
    public function __construct(private ImportService $service) {}

    public function fields(Request $r)
    {
        return [
            'fields' => ImportService::fieldsFor($r->query('kind', 'register')),
            // Only mappings made for this kind of upload (their fields all exist here).
            'saved_mappings' => ImportMapping::latest()->get(['id', 'name', 'source_name', 'column_map'])
                ->filter(fn ($m) => ! array_diff(array_keys($m->column_map ?? []), array_keys(ImportService::fieldsFor($r->query('kind', 'register')))))->values(),
        ];
    }

    public function index(Request $r)
    {
        return ImportBatch::with('uploader:id,name')->where('kind', $r->query('kind', 'register'))->latest()->paginate(20);
    }

    public function store(Request $r)
    {
        $r->validate([
            'file' => 'required|file|max:'.config('bsguss.import.max_upload_kb').'|mimes:csv,txt,xlsx,ods',
            'source_name' => 'required|string|max:200',
            'kind' => 'nullable|in:register,secondary',
        ]);

        return response()->json($this->service->create($r->file('file'), $r->source_name, $r->user(), $r->input('kind', 'register')), 201);
    }

    public function show(ImportBatch $batch)
    {
        $batch->load('uploader:id,name', 'committer:id,name');

        return $batch->toArray() + [
            'progress' => $batch->total_rows ? round($batch->processed_rows / $batch->total_rows * 100) : 0,
            'claimed' => $batch->kind === 'secondary' ? 0 : $batch->students()->where('record_status', '!=', 'unclaimed')->count(),
            'can_rollback' => $batch->status === 'committed' && ($batch->kind === 'secondary'
                ? ! \App\Models\SecondaryPupil::where('import_batch_id', $batch->id)->where(fn ($q) => $q->where('status', '!=', 'nominated')->orWhereHas('payments')->orWhereHas('screening'))->exists()
                : ! $batch->students()->where('record_status', '!=', 'unclaimed')->exists()),
            'queue' => in_array($batch->status, ['staging', 'committing'], true) ? $this->queueState() : null,
        ];
    }

    /**
     * Imports run on the "imports" queue. If jobs are waiting and none has been picked up for a while,
     * no worker is listening on that queue: say so instead of leaving the officer on a frozen progress bar.
     */
    private function queueState(): ?array
    {
        $connection = config('queue.default');
        if ($connection !== 'database') {
            return ['driver' => $connection, 'worker_idle' => false];
        }
        $table = config('queue.connections.database.table', 'jobs');
        $jobs = DB::table($table)->where('queue', 'imports');
        $waiting = (clone $jobs)->whereNull('reserved_at')->count();
        $running = (clone $jobs)->whereNotNull('reserved_at')->count();
        $oldest = (clone $jobs)->whereNull('reserved_at')->min('created_at');

        return [
            'driver' => 'database',
            'waiting' => $waiting,
            'running' => $running,
            'worker_idle' => $waiting > 0 && $running === 0 && $oldest && time() - (int) $oldest > 15,
            'command' => 'php artisan queue:work --queue=imports,notifications,default',
        ];
    }

    public function map(Request $r, ImportBatch $batch)
    {
        $data = $r->validate([
            'column_map' => 'required|array',
            'column_map.*' => 'nullable|string',
            'save_as' => 'nullable|string|max:120',
        ]);
        $map = array_filter($data['column_map'], fn ($v) => $v !== null && $v !== '' && in_array($v, $batch->headers, true));
        $unknown = array_diff(array_keys($map), array_keys(ImportService::fieldsFor($batch->kind)));
        if ($unknown) {
            throw ValidationException::withMessages(['column_map' => 'Unknown fields: '.implode(', ', $unknown)]);
        }
        if (! empty($data['save_as'])) {
            ImportMapping::create(['name' => $data['save_as'], 'source_name' => $batch->source_name, 'column_map' => $map, 'created_by' => $r->user()->id]);
        }
        $this->service->start($batch, $map);

        return $this->show($batch->fresh());
    }

    public function rows(Request $r, ImportBatch $batch)
    {
        $q = $batch->rows()->with('duplicateOf:id,surname,first_name,date_of_birth')
            ->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->when($r->boolean('excluded'), fn ($q) => $q->where('excluded', true))
            ->when($r->q, fn ($q) => $q->whereRaw('lower(cast(raw as char character set utf8mb4)) like ?', ['%'.mb_strtolower($r->q).'%']))
            ->orderBy('row_number');

        return $q->paginate(min((int) $r->input('per_page', 50), 200));
    }

    public function fixRow(Request $r, ImportBatch $batch, ImportRow $row)
    {
        abort_unless($row->import_batch_id === $batch->id, 404);
        if (! in_array($batch->status, ['validated', 'failed'], true) || $row->status === 'committed') {
            throw ValidationException::withMessages(['row' => 'Rows can only be fixed before commit.']);
        }
        $r->validate(['raw' => 'required|array']);
        $changes = array_intersect_key($r->raw, array_flip($batch->headers));

        return $this->service->fixRow($row, $changes);
    }

    /** Exclude a row, or include a duplicate the officer has checked is a different person. */
    public function setRowState(Request $r, ImportBatch $batch, ImportRow $row)
    {
        abort_unless($row->import_batch_id === $batch->id, 404);
        $r->validate(['action' => 'required|in:exclude,include,not_duplicate']);
        if ($row->status === 'committed') {
            throw ValidationException::withMessages(['row' => 'Row is already committed.']);
        }
        match ($r->action) {
            'exclude' => $row->update(['excluded' => true]),
            'include' => $row->update(['excluded' => false]),
            'not_duplicate' => $row->update(['status' => $row->errors ? 'error' : 'warning', 'duplicate_of_student_id' => null, 'duplicate_of_row' => null,
                'warnings' => array_merge($row->warnings ?? [], ['duplicate' => 'Checked by officer: not a duplicate'])]),
        };
        $this->service->recount($batch);
        Audit::log('import.row_'.$r->action, $row);

        return $row->fresh();
    }

    /** Error and warning report as CSV so officers can fix it offline. */
    public function report(ImportBatch $batch): StreamedResponse
    {
        return response()->streamDownload(function () use ($batch) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge(['row_number', 'status', 'problems'], $batch->headers));
            $batch->rows()->whereIn('status', ['error', 'warning', 'duplicate'])->orderBy('row_number')
                ->chunk(1000, function ($rows) use ($out, $batch) {
                    foreach ($rows as $row) {
                        $problems = collect($row->errors ?? [])->merge($row->warnings ?? [])->values()->implode('; ');
                        fputcsv($out, array_merge([$row->row_number, $row->status, $problems], array_map(fn ($h) => $row->raw[$h] ?? '', $batch->headers)));
                    }
                });
            fclose($out);
        }, 'import_'.$batch->id.'_report.csv', ['Content-Type' => 'text/csv']);
    }

    public function requestCommit(Request $r, ImportBatch $batch)
    {
        $this->service->requestCommit($batch, $r->user());

        return $this->show($batch->fresh());
    }

    public function approveCommit(Request $r, ImportBatch $batch)
    {
        $this->service->approveCommit($batch, $r->user());

        return $this->show($batch->fresh());
    }

    public function rollback(Request $r, ImportBatch $batch)
    {
        $removed = $this->service->rollback($batch, $r->user());

        return ['message' => "{$removed} records removed", 'batch' => $this->show($batch->fresh())];
    }

    /** ZIP of legacy photos named by JAMB or SSCE number, e.g. 20231234567AB.jpg */
    public function photos(Request $r, ImportBatch $batch)
    {
        $r->validate(['file' => 'required|file|mimes:zip|max:512000']);
        $zip = new ZipArchive;
        abort_unless($zip->open($r->file('file')->getRealPath()) === true, 422, 'Could not open the ZIP file.');
        $matched = 0;
        $unmatched = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, ['jpg', 'jpeg', 'png'], true) || str_starts_with(basename($name), '.')) {
                continue;
            }
            $key = Normalizer::examNumber(pathinfo($name, PATHINFO_FILENAME));
            $ids = JambRecord::where('reg_no', $key)->pluck('student_id')->merge(SsceRecord::where('exam_number', $key)->pluck('student_id'));
            $student = $ids->isEmpty() ? null : Student::where('import_batch_id', $batch->id)->whereIn('id', $ids)->first();
            if (! $student) {
                $unmatched[] = basename($name);

                continue;
            }
            $path = "legacy_photos/{$student->id}.{$ext}";
            Storage::disk('local')->put($path, $zip->getFromIndex($i));
            $student->update(['legacy_photo_path' => $path]);
            $matched++;
        }
        $zip->close();
        Audit::log('import.photos', $batch, ['matched' => $matched, 'unmatched' => count($unmatched)]);

        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    public function notify(Request $r, ImportBatch $batch)
    {
        $ids = $batch->students()->where('record_status', 'unclaimed')->whereNotNull('phone')->pluck('id');
        $ids->chunk(500)->each(fn ($c) => SendClaimInvitations::dispatch($c->values()->all()));
        Audit::log('import.notified', $batch, ['count' => $ids->count()]);

        return ['queued' => $ids->count()];
    }
}

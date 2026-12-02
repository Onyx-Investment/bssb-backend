<?php

namespace App\Services\Import;

use App\Jobs\CommitImportBatch;
use App\Jobs\FinaliseImportValidation;
use App\Jobs\StageImportBatch;
use App\Jobs\ValidateImportRows;
use App\Models\AdmissionRecord;
use App\Models\Guardian;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\JambRecord;
use App\Models\SsceRecord;
use App\Models\Student;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ImportService
{
    public const KINDS = ['register' => 'Register (tertiary)', 'secondary' => 'Secondary school students'];

    public static function fieldsFor(string $kind): array
    {
        return config($kind === 'secondary' ? 'bsguss.secondary_import_fields' : 'bsguss.import_fields');
    }

    private function validator(ImportBatch $batch): RowValidator|SecondaryRowValidator
    {
        return $batch->kind === 'secondary' ? new SecondaryRowValidator : new RowValidator;
    }

    public function create(UploadedFile $file, string $sourceName, User $user, string $kind = 'register'): ImportBatch
    {
        $path = $file->storeAs('imports', now()->format('Ymd_His').'_'.uniqid().'.'.strtolower($file->getClientOriginalExtension()), 'local');
        $headers = SpreadsheetReader::headers(Storage::disk('local')->path($path));
        if (! $headers) {
            throw ValidationException::withMessages(['file' => 'The file has no header row.']);
        }

        $batch = ImportBatch::create([
            'kind' => $kind,
            'source_name' => $sourceName,
            'original_filename' => $file->getClientOriginalName(),
            'file_path' => $path,
            'headers' => $headers,
            'column_map' => SpreadsheetReader::suggestMapping($headers, $kind === 'secondary' ? SecondaryRowValidator::SYNONYMS : null),
            'status' => 'uploaded',
            'uploaded_by' => $user->id,
        ]);
        Audit::log('import.uploaded', $batch, ['file' => $batch->original_filename]);

        return $batch;
    }

    public function start(ImportBatch $batch, array $columnMap): void
    {
        $missing = collect(self::fieldsFor($batch->kind))
            ->filter(fn ($f) => $f['required'] ?? false)->keys()
            ->reject(fn ($k) => isset($columnMap[$k]) || (in_array($k, ['surname', 'first_name']) && isset($columnMap['full_name'])));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['column_map' => 'Map these required fields: '.$missing->implode(', ')]);
        }
        if (! in_array($batch->status, ['uploaded', 'mapped', 'validated', 'failed'], true)) {
            throw ValidationException::withMessages(['status' => 'This batch cannot be re-mapped now.']);
        }

        $batch->rows()->delete();
        $batch->update([
            'column_map' => $columnMap, 'status' => 'staging', 'failure_message' => null,
            'total_rows' => 0, 'processed_rows' => 0, 'valid_rows' => 0, 'warning_rows' => 0, 'error_rows' => 0, 'duplicate_rows' => 0,
        ]);
        StageImportBatch::dispatch($batch->id);
    }

    /** Copies file rows into import_rows, then queues validation in chunks. */
    public function stage(ImportBatch $batch): void
    {
        $headers = $batch->headers;
        $buffer = [];
        $rowNo = 1;
        $now = now();
        foreach (SpreadsheetReader::rows(Storage::disk('local')->path($batch->file_path)) as $values) {
            $rowNo++;
            $assoc = [];
            foreach ($headers as $i => $h) {
                $v = $values[$i] ?? null;
                $assoc[$h !== '' ? $h : "column_$i"] = $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v;
            }
            $buffer[] = ['import_batch_id' => $batch->id, 'row_number' => $rowNo, 'raw' => json_encode($assoc), 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now];
            if (count($buffer) >= 500) {
                ImportRow::insert($buffer);
                $buffer = [];
            }
        }
        if ($buffer) {
            ImportRow::insert($buffer);
        }
        $total = $batch->rows()->count();
        $batch->update(['total_rows' => $total]);

        $size = config('bsguss.import.chunk_size');
        $ids = $batch->rows()->orderBy('id')->pluck('id');
        $jobs = $ids->chunk($size)->map(fn ($c) => new ValidateImportRows($batch->id, $c->first(), $c->last()))->values()->all();
        $jobs[] = new FinaliseImportValidation($batch->id);
        Bus::chain($jobs)->dispatch();
    }

    public function validateRange(ImportBatch $batch, int $fromId, int $toId): void
    {
        $validator = $this->validator($batch);
        $rows = $batch->rows()->whereBetween('id', [$fromId, $toId])->get();
        foreach ($rows as $row) {
            $r = $validator->validate($row->raw, $batch->column_map);
            $row->update($r);
        }
        $batch->increment('processed_rows', $rows->count());
    }

    /** Flags rows that repeat an earlier row in the same file, then totals the batch. */
    public function finalise(ImportBatch $batch): void
    {
        $seen = ['jamb' => [], 'nin' => [], 'ssce' => [], 'person' => []];
        $batch->rows()->whereIn('status', ['valid', 'warning'])->orderBy('row_number')
            ->select(['id', 'row_number', 'normalised', 'warnings', 'status'])
            ->chunkById(2000, function ($rows) use (&$seen, $batch) {
                foreach ($rows as $row) {
                    $n = $row->normalised;
                    $keys = $batch->kind === 'secondary' ? array_filter([
                        'person' => ($n['surname'] ?? '').'|'.($n['first_name'] ?? '').'|'.($n['school_name'] ?? '').'|'.($n['class_level'] ?? ''),
                        'nin' => $n['admission_number'] ? ($n['school_name'] ?? '').'|'.$n['admission_number'] : null,
                    ]) : array_filter([
                        'jamb' => $n['jamb_reg_no'] ?? null,
                        'nin' => $n['nin'] ?? null,
                        'ssce' => isset($n['ssce_exam_number']) ? ($n['ssce_body'] ?? '').$n['ssce_exam_number'] : null,
                        'person' => ($n['surname'] ?? '').'|'.($n['first_name'] ?? '').'|'.($n['date_of_birth'] ?? '').'|'.($n['lga_id'] ?? ''),
                    ]);
                    $dupOf = null;
                    foreach ($keys as $type => $k) {
                        if (isset($seen[$type][$k])) {
                            $dupOf = [$seen[$type][$k], $type];
                            break;
                        }
                    }
                    if ($dupOf) {
                        $w = $row->warnings ?? [];
                        $w['duplicate'] = "Repeats row {$dupOf[0]} in this file ({$dupOf[1]})";
                        $row->update(['status' => 'duplicate', 'duplicate_of_row' => $dupOf[0], 'warnings' => $w]);
                    } else {
                        foreach ($keys as $type => $k) {
                            $seen[$type][$k] = $row->row_number;
                        }
                    }
                }
            });

        $this->recount($batch);
        $batch->update(['status' => 'validated']);
        Audit::log('import.validated', $batch, $batch->only(['total_rows', 'valid_rows', 'warning_rows', 'error_rows', 'duplicate_rows']));
    }

    public function recount(ImportBatch $batch): void
    {
        $counts = $batch->rows()->where('excluded', false)->select('status', DB::raw('count(*) as c'))->groupBy('status')->pluck('c', 'status');
        $batch->update([
            'valid_rows' => $counts['valid'] ?? 0,
            'warning_rows' => $counts['warning'] ?? 0,
            'error_rows' => $counts['error'] ?? 0,
            'duplicate_rows' => $counts['duplicate'] ?? 0,
            'committed_rows' => $counts['committed'] ?? 0,
        ]);
    }

    /** Applies an officer's inline fix to one row and re-validates it. */
    public function fixRow(ImportRow $row, array $rawChanges): ImportRow
    {
        $raw = array_merge($row->raw, $rawChanges);
        $r = $this->validator($row->batch)->validate($raw, $row->batch->column_map);
        $row->update(['raw' => $raw] + $r);
        $this->recount($row->batch);
        Audit::log('import.row_fixed', $row, ['changes' => array_keys($rawChanges)]);

        return $row;
    }

    public function requestCommit(ImportBatch $batch, User $user): void
    {
        if ($batch->status !== 'validated') {
            throw ValidationException::withMessages(['status' => 'Only validated batches can be committed.']);
        }
        $batch->update(['commit_requested_by' => $user->id]);
        Audit::log('import.commit_requested', $batch);
    }

    public function approveCommit(ImportBatch $batch, User $approver): void
    {
        if ($batch->status !== 'validated' || ! $batch->commit_requested_by) {
            throw ValidationException::withMessages(['status' => 'This batch has no pending commit request.']);
        }
        if ($batch->commit_requested_by === $approver->id && ! $approver->canApproveOwn()) {
            throw ValidationException::withMessages(['status' => 'A different person must approve the commit.']);
        }
        $batch->update(['status' => 'committing', 'committed_by' => $approver->id]);
        CommitImportBatch::dispatch($batch->id);
    }

    /** Creates student records from valid and warning rows, in one go. Used by tests and the console. */
    public function commit(ImportBatch $batch): void
    {
        while ($this->commitSlice($batch) > 0) {
        }
        $this->finishCommit($batch);
    }

    /**
     * Creates up to $limit student records and returns how many rows are still waiting.
     * Each queued job handles one slice so no job runs long enough to hit the queue's retry_after,
     * and the batch's committed count moves as the work goes on.
     */
    public function commitSlice(ImportBatch $batch, int $limit = 2000): int
    {
        $pending = fn () => $batch->rows()->whereIn('status', ['valid', 'warning'])->where('excluded', false)
            ->whereNull($batch->kind === 'secondary' ? 'secondary_pupil_id' : 'student_id');
        $rows = $pending()->orderBy('id')->limit($limit)->get();

        foreach ($rows->chunk(500) as $chunk) {
            DB::transaction(fn () => $batch->kind === 'secondary' ? $this->commitSecondaryRows($batch, $chunk) : $this->commitRows($batch, $chunk));
        }

        $batch->update(['committed_rows' => $batch->rows()->where('status', 'committed')->count()]);

        return $pending()->count();
    }

    public function finishCommit(ImportBatch $batch): void
    {
        $this->recount($batch);
        $batch->update(['status' => 'committed', 'committed_at' => now()]);
        Audit::log('import.committed', $batch, ['rows' => $batch->committed_rows]);
    }

    /** One insert per student (the model encrypts the NIN and sets its hash); related records and row updates go in bulk. */
    private function commitRows(ImportBatch $batch, $rows): void
    {
        $locked = ['surname', 'first_name', 'other_names', 'date_of_birth', 'gender', 'lga_id', 'nin', 'phone'];
        $now = now();
        $jamb = $ssce = $admission = $guardians = $map = [];

        foreach ($rows as $row) {
            $n = $row->normalised;
            $student = Student::create([
                'source' => Student::SOURCE_LEGACY,
                'import_batch_id' => $batch->id,
                'record_status' => 'unclaimed',
                'surname' => $n['surname'],
                'first_name' => $n['first_name'],
                'other_names' => $n['other_names'],
                'date_of_birth' => $n['date_of_birth'],
                'gender' => $n['gender'],
                'nin' => $n['nin'],
                'phone' => $n['phone'],
                'email' => $n['email'],
                'lga_id' => $n['lga_id'],
                'ward_id' => $n['ward_id'],
                'ward_name' => $n['ward_id'] ? null : $n['ward_raw'],
                'community' => $n['community'],
                'residential_address' => $n['residential_address'],
                'school_name' => $n['school_name'],
                'school_graduation_year' => $n['school_graduation_year'],
                'legacy_extra' => $this->unmappedColumns($row->raw, $batch->column_map),
                'locked_fields' => array_values(array_filter($locked, fn ($f) => ! empty($n[$f]))),
            ]);
            $id = $student->id;
            $map[$row->id] = $id;
            $ts = ['created_at' => $now, 'updated_at' => $now];

            if ($n['jamb_reg_no']) {
                $jamb[] = ['student_id' => $id, 'reg_no' => $n['jamb_reg_no'], 'exam_year' => $n['jamb_year'], 'score' => $n['jamb_score']] + $ts;
            }
            if ($n['ssce_exam_number'] || $n['ssce_body']) {
                $ssce[] = ['student_id' => $id, 'exam_body' => $n['ssce_body'] ?? 'WAEC', 'exam_year' => $n['ssce_year'], 'exam_number' => $n['ssce_exam_number']] + $ts;
            }
            if ($n['institution_id']) {
                $admission[] = ['student_id' => $id, 'institution_id' => $n['institution_id'], 'department' => $n['course_raw']] + $ts;
            }
            if ($n['guardian_name'] && $n['guardian_phone']) {
                $guardians[] = ['student_id' => $id, 'name' => $n['guardian_name'], 'relationship' => 'parent', 'phone' => $n['guardian_phone']] + $ts;
            }
        }

        $jamb && DB::table('jamb_records')->insert($jamb);
        $ssce && DB::table('ssce_records')->insert($ssce);
        $admission && DB::table('admission_records')->insert($admission);
        $guardians && DB::table('guardians')->insert($guardians);

        if ($map) {
            $cases = implode(' ', array_fill(0, count($map), 'WHEN ? THEN ?'));
            $bindings = [];
            foreach ($map as $rowId => $studentId) {
                array_push($bindings, $rowId, $studentId);
            }
            DB::update(
                "UPDATE import_rows SET status = 'committed', student_id = CASE id {$cases} END, updated_at = ? WHERE id IN (".implode(',', array_fill(0, count($map), '?')).')',
                [...$bindings, $now, ...array_keys($map)]
            );
        }
    }

    /**
     * Secondary school students: each row becomes a student waiting for screening and approval,
     * enrolled in the name of the officer who asked for the commit. Schools not yet on the list are added.
     */
    private function commitSecondaryRows(ImportBatch $batch, $rows): void
    {
        $programme = \App\Models\ScholarshipProgramme::active('secondary')
            ?? throw ValidationException::withMessages(['status' => 'There is no active secondary school programme.']);
        foreach ($rows as $row) {
            $n = $row->normalised;
            $schoolId = $n['school_id'] ?: \App\Models\SecondarySchool::firstOrCreate(
                ['name' => $n['school_name'], 'lga_id' => $n['school_lga_id']], ['ownership' => 'public', 'created_by' => $batch->commit_requested_by]
            )->id;
            $pupil = \App\Models\SecondaryPupil::create([
                'reference' => sprintf('%s-SEC/%d/%06d', config('bsguss.reference_prefix'), $programme->year, \App\Support\ReferenceGenerator::next("secondary:{$programme->year}")),
                'scholarship_programme_id' => $programme->id,
                'import_batch_id' => $batch->id,
                'secondary_school_id' => $schoolId,
                'status' => 'nominated',
                'nominated_by' => $batch->commit_requested_by ?? $batch->uploaded_by,
            ] + array_intersect_key($n, array_flip(['class_level', 'admission_number', 'surname', 'first_name', 'other_names', 'gender', 'date_of_birth', 'lga_id', 'ward_name',
                'community', 'address', 'guardian_name', 'guardian_relationship', 'guardian_phone', 'guardian_occupation', 'household_size', 'household_income',
                'indigence_reasons', 'indigence_note', 'annual_fee', 'pay_to'])));
            $row->update(['status' => 'committed', 'secondary_pupil_id' => $pupil->id]);
        }
    }

    public function rollback(ImportBatch $batch, User $user): int
    {
        if ($batch->status !== 'committed') {
            throw ValidationException::withMessages(['status' => 'Only committed batches can be rolled back.']);
        }
        if ($batch->kind === 'secondary') {
            $pupils = \App\Models\SecondaryPupil::where('import_batch_id', $batch->id);
            if ((clone $pupils)->where(fn ($q) => $q->where('status', '!=', 'nominated')->orWhereHas('payments')->orWhereHas('screening'))->exists()) {
                throw ValidationException::withMessages(['status' => 'Some students from this upload have been screened, approved or paid. Withdraw single students instead.']);
            }
            $count = 0;
            DB::transaction(function () use ($batch, $user, $pupils, &$count) {
                $count = (clone $pupils)->count();
                $batch->rows()->where('status', 'committed')->update(['status' => 'warning', 'secondary_pupil_id' => null]);
                (clone $pupils)->get()->each->delete();
                $batch->update(['status' => 'rolled_back', 'rolled_back_by' => $user->id, 'rolled_back_at' => now(), 'committed_rows' => 0]);
            });
            Audit::log('import.rolled_back', $batch, ['secondary_students_removed' => $count]);

            return $count;
        }
        if ($batch->students()->where('record_status', '!=', 'unclaimed')->exists()) {
            throw ValidationException::withMessages(['status' => 'Some records in this batch have been claimed. Archive single records instead.']);
        }
        $count = 0;
        DB::transaction(function () use ($batch, $user, &$count) {
            $count = $batch->students()->count();
            $batch->rows()->where('status', 'committed')->update(['status' => 'warning', 'student_id' => null]);
            Student::where('import_batch_id', $batch->id)->get()->each->forceDelete();
            $batch->update(['status' => 'rolled_back', 'rolled_back_by' => $user->id, 'rolled_back_at' => now(), 'committed_rows' => 0]);
        });
        Audit::log('import.rolled_back', $batch, ['students_removed' => $count]);

        return $count;
    }

    private function unmappedColumns(array $raw, array $map): ?array
    {
        $extra = array_diff_key($raw, array_flip(array_values($map)));
        $extra = array_filter($extra, fn ($v) => $v !== null && $v !== '');

        return $extra ?: null;
    }
}

<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DuplicateFlag;
use App\Models\JambRecord;
use App\Models\SsceRecord;
use App\Models\Student;

class DuplicateService
{
    public function flag(int $studentId, int $otherId, string $type, ?float $score = null, ?string $note = null): ?DuplicateFlag
    {
        if ($studentId === $otherId) {
            return null;
        }
        [$a, $b] = $studentId < $otherId ? [$studentId, $otherId] : [$otherId, $studentId];

        return DuplicateFlag::firstOrCreate(
            ['student_id' => $a, 'other_student_id' => $b, 'match_type' => $type],
            ['score' => $score, 'note' => $note, 'status' => 'open']
        );
    }

    /** Runs the cheap identity checks for one student and records any matches. Returns number of new flags. */
    public function scan(Student $s): int
    {
        $before = DuplicateFlag::count();
        foreach ($s->jambRecords as $j) {
            JambRecord::where('reg_no', $j->reg_no)->where('student_id', '!=', $s->id)
                ->pluck('student_id')->each(fn ($id) => $this->flag($s->id, $id, 'jamb'));
        }
        if ($s->nin_hash) {
            Student::where('nin_hash', $s->nin_hash)->where('id', '!=', $s->id)
                ->pluck('id')->each(fn ($id) => $this->flag($s->id, $id, 'nin'));
        }
        foreach ($s->ssceRecords as $r) {
            if ($r->exam_number) {
                SsceRecord::where('exam_body', $r->exam_body)->where('exam_number', $r->exam_number)->where('student_id', '!=', $s->id)
                    ->pluck('student_id')->each(fn ($id) => $this->flag($s->id, $id, 'ssce'));
            }
        }
        $hashes = $s->documents()->pluck('sha256');
        if ($hashes->isNotEmpty()) {
            Document::whereIn('sha256', $hashes)->where('student_id', '!=', $s->id)
                ->pluck('student_id')->unique()->each(fn ($id) => $this->flag($s->id, $id, 'document', null, 'Same file uploaded by another applicant'));
        }

        return DuplicateFlag::count() - $before;
    }

    public function openFlagsFor(int $studentId)
    {
        return DuplicateFlag::where('status', 'open')
            ->where(fn ($q) => $q->where('student_id', $studentId)->orWhere('other_student_id', $studentId))->get();
    }
}

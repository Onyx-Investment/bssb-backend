<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\DuplicateFlag;
use App\Models\Student;
use App\Services\ApplicationService;
use App\Services\Biometrics\EnrolmentService;
use App\Support\Audit;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;

class DuplicateController extends Controller
{
    public function index(Request $r)
    {
        $summary = fn (Student $s) => [
            'id' => $s->id,
            'full_name' => $s->full_name,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'lga' => $s->lga?->name,
            'source' => $s->source,
            'record_status' => $s->record_status,
            'jamb_reg_no' => $s->jambRecords->first()?->reg_no,
            'application' => $s->applications->first()?->only(['id', 'reference', 'status']),
            'photos' => array_map(fn ($p) => ['kind' => $p['kind'], 'url' => $p['url']], StudentPresenter::photos($s)),
        ];

        return DuplicateFlag::with(['student.lga', 'student.jambRecords', 'student.applications', 'otherStudent.lga', 'otherStudent.jambRecords', 'otherStudent.applications'])
            ->when($r->status, fn ($q) => $q->where('status', $r->status), fn ($q) => $q->where('status', 'open'))
            ->when($r->match_type, fn ($q) => $q->where('match_type', $r->match_type))
            ->latest()->paginate(25)
            ->through(fn ($f) => [
                'id' => $f->id,
                'match_type' => $f->match_type,
                'score' => $f->score,
                'note' => $f->note,
                'status' => $f->status,
                'created_at' => $f->created_at,
                'a' => $summary($f->student),
                'b' => $summary($f->otherStudent),
            ]);
    }

    /**
     * not_duplicate: two different people.
     * disqualify: the same person applied twice or someone impersonated; the chosen student's application is rejected.
     */
    public function resolve(Request $r, DuplicateFlag $flag, ApplicationService $apps, EnrolmentService $enrol)
    {
        $data = $r->validate([
            'resolution' => 'required|in:not_duplicate,disqualify',
            'disqualify_student_id' => 'required_if:resolution,disqualify|nullable|in:'.$flag->student_id.','.$flag->other_student_id,
            'note' => 'required|string|max:1000',
        ]);
        $flag->update([
            'status' => $data['resolution'] === 'not_duplicate' ? 'not_duplicate' : 'disqualified',
            'note' => trim(($flag->note ? $flag->note."\n" : '').$data['note']),
            'resolved_by' => $r->user()->id,
            'resolved_at' => now(),
        ]);
        if ($data['resolution'] === 'disqualify') {
            $app = Application::where('student_id', $data['disqualify_student_id'])->latest()->first();
            if ($app) {
                $apps->reject($app, 'Duplicate record: '.$data['note'], $r->user());
            }
        }
        // Clear a fingerprint duplicate hold on both students' enrolments.
        foreach ([$flag->student, $flag->otherStudent] as $s) {
            $e = $s->enrolment;
            if ($e && $e->status === 'duplicate_flagged' && ! DuplicateFlag::where('status', 'open')->where('match_type', 'fingerprint')
                ->where(fn ($q) => $q->where('student_id', $s->id)->orWhere('other_student_id', $s->id))->exists()) {
                $e->update(['status' => $e->exceptions()->exists() ? 'enrolled_with_exception' : 'enrolled']);
                $enrol->syncCheck($s, $r->user());
            }
        }
        Audit::log('duplicate.'.$flag->status, $flag, $data);

        return $flag->fresh();
    }
}

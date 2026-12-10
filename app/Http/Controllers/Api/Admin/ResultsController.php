<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicResult;
use App\Services\AcademicResultService;
use App\Support\AcademicStanding;
use Illuminate\Http\Request;

/**
 * Results (CGPA) that continuing scholars give each session. Officers confirm the CGPA against the uploaded
 * result; a supervisor decides on those below the minimum for their kind of institution.
 */
class ResultsController extends Controller
{
    public function __construct(private AcademicResultService $results) {}

    public function index(Request $r)
    {
        $session = $r->query('session') ?: AcademicResultService::currentSession();
        $status = $r->query('status', 'submitted');
        $rows = AcademicResult::with(['student:id,surname,first_name,other_names,phone,lga_id', 'student.lga:id,name', 'institution:id,name,acronym,category,country',
            'application:id,reference,applicant_type,status', 'document', 'verifier:id,name', 'decider:id,name'])
            ->when($session, fn ($q) => $q->where('for_session', $session))
            ->when($status === 'submitted', fn ($q) => $q->where('status', 'submitted'))
            ->when($status === 'below_minimum', fn ($q) => $q->where('status', 'verified')->where('meets_minimum', false)->whereNull('decision'))
            ->when($status === 'good', fn ($q) => $q->where('status', 'verified')->where(fn ($w) => $w->where('meets_minimum', true)->orWhere('decision', 'continue')))
            ->when($status === 'discontinued', fn ($q) => $q->where('decision', 'discontinue'))
            ->when($status === 'rejected', fn ($q) => $q->where('status', 'rejected'))
            ->when($r->q, function ($q) use ($r) {
                $t = trim($r->q);
                $q->where(fn ($w) => $w->where('school_id_number', 'like', "%{$t}%")
                    ->orWhereHas('student', fn ($s) => $s->where('surname', 'like', "%{$t}%")->orWhere('first_name', 'like', "%{$t}%")->orWhere('phone', 'like', "%{$t}%"))
                    ->orWhereHas('application', fn ($a) => $a->where('reference', 'like', "%{$t}%")));
            })
            ->orderBy('created_at')->paginate(30);

        $rows->getCollection()->transform(fn (AcademicResult $x) => $x->summary() + [
            'student' => ['id' => $x->student_id, 'name' => $x->student?->full_name, 'phone' => $x->student?->phone, 'lga' => $x->student?->lga?->name],
            'institution' => $x->institution ? ['name' => $x->institution->name, 'country' => $x->institution->country, 'kind' => AcademicStanding::KINDS[AcademicStanding::kindOf($x->institution)]] : null,
            'application' => $x->application?->only(['id', 'reference', 'applicant_type', 'status']),
            'document_url' => $x->document?->signedUrl(),
            'document_name' => $x->document?->original_name,
            'verified_by' => $x->verifier?->name,
            'decided_by' => $x->decider?->name,
            // The minimum for this student, on the scale they gave, before an officer confirms it.
            'expected_minimum' => AcademicStanding::minimumOn($x->institution, (float) $x->scale),
        ]);

        return ['session' => $session, 'results' => $rows, 'counts' => $this->counts($session), 'standing' => AcademicStanding::settings(), 'kinds' => AcademicStanding::KINDS];
    }

    private function counts(?string $session): array
    {
        $base = fn () => AcademicResult::when($session, fn ($q) => $q->where('for_session', $session));

        return [
            'submitted' => $base()->where('status', 'submitted')->count(),
            'below_minimum' => $base()->where('status', 'verified')->where('meets_minimum', false)->whereNull('decision')->count(),
            'good' => $base()->where('status', 'verified')->where(fn ($w) => $w->where('meets_minimum', true)->orWhere('decision', 'continue'))->count(),
            'discontinued' => $base()->where('decision', 'discontinue')->count(),
            'rejected' => $base()->where('status', 'rejected')->count(),
        ];
    }

    public function verify(Request $r, AcademicResult $result)
    {
        $data = $r->validate(['cgpa' => 'required|numeric|min:0|max:10', 'scale' => 'required|numeric|in:4,5,7,10', 'note' => 'nullable|string|max:500']);

        return $this->results->verify($result, (float) $data['cgpa'], (float) $data['scale'], $r->user(), $data['note'] ?? null)->summary();
    }

    public function reject(Request $r, AcademicResult $result)
    {
        $data = $r->validate(['reason' => 'required|string|max:500']);

        return $this->results->reject($result, $data['reason'], $r->user())->summary();
    }

    public function decide(Request $r, AcademicResult $result)
    {
        $data = $r->validate(['decision' => 'required|in:continue,discontinue', 'note' => 'required|string|max:500']);

        return $this->results->decide($result, $data['decision'], $data['note'], $r->user())->summary();
    }
}

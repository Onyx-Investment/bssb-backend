<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ScholarshipProgramme;
use App\Services\MeritScore;
use App\Support\Audit;
use Illuminate\Http\Request;

/** Top candidates by submitted results, for the Governor (executive) and the super admin. */
class RankingController extends Controller
{
    private const DECIDED_OUT = ['draft', 'rejected', 'withdrawn'];

    private const VERIFIED = ['verified', 'eligible', 'assessed', 'shortlisted', 'selected', 'reserve', 'approved', 'awarded'];

    public function index(Request $r)
    {
        $data = $r->validate([
            'limit' => 'nullable|integer|in:25,50,100,250,500',
            'lga_id' => 'nullable|integer',
            'category' => 'nullable|in:university,polytechnic,college_of_education',
            'gender' => 'nullable|in:male,female',
            'scope' => 'nullable|in:submitted,verified',
        ]);
        $limit = (int) ($data['limit'] ?? 50);
        $scope = $data['scope'] ?? 'submitted';

        $apps = Application::query()
            ->whereNotIn('status', self::DECIDED_OUT)
            ->when($scope === 'verified', fn ($q) => $q->whereIn('status', self::VERIFIED))
            ->whereHas('student', function ($s) use ($r, $data) {
                $s->inLgas($r->user()->scopedLgaIds())
                    ->when($data['lga_id'] ?? null, fn ($q, $v) => $q->where('lga_id', $v))
                    ->when($data['gender'] ?? null, fn ($q, $v) => $q->where('gender', $v))
                    ->when($data['category'] ?? null, fn ($q, $v) => $q->whereHas('scholarshipAdmission.institution', fn ($i) => $i->where('category', $v)));
            })
            ->with(['student:id,surname,first_name,other_names,gender,lga_id,date_of_birth', 'student.lga:id,name', 'student.jambRecords:id,student_id,score',
                'student.ssceRecords:id,student_id,subjects,exam_body', 'student.scholarshipAdmission.institution:id,name,acronym,category,state', 'student.scholarshipAdmission.course:id,name'])
            ->get(['id', 'student_id', 'reference', 'status', 'submitted_at', 'score']);

        $rules = ScholarshipProgramme::active()?->selectionRules() ?? ScholarshipProgramme::DEFAULT_SELECTION;
        $rows = $apps->map(function (Application $a) use ($rules) {
            $m = MeritScore::for($a->student, $rules);
            if ((float) $a->score !== $m['score']) {
                $a->forceFill(['score' => $m['score']])->saveQuietly();
            }
            $adm = $a->student->scholarshipAdmission;

            return [
                'application_id' => $a->id,
                'reference' => $a->reference,
                'status' => $a->status,
                'student_id' => $a->student->id,
                'full_name' => $a->student->full_name,
                'gender' => $a->student->gender,
                'lga' => $a->student->lga?->name,
                'institution' => $adm?->institution?->acronym ?? $adm?->institution?->name,
                'course' => $adm?->course?->name ?? $adm?->department,
                'jamb' => $m['jamb'],
                'jamb_points' => $m['jamb_points'],
                'ssce_points' => $m['ssce_points'],
                'bonus' => $m['bonus'],
                'best_five' => $m['best_five'],
                'score' => $m['score'],
            ];
        })->sortBy([['score', 'desc'], ['jamb', 'desc']])->values();

        Audit::log('rankings.viewed', null, ['scope' => $scope, 'limit' => $limit]);

        return [
            'total' => $rows->count(),
            'weights' => ['jamb' => (float) $rules['jamb_weight'], 'ssce' => (float) $rules['ssce_weight'], 'grade_points' => MeritScore::GRADE_POINTS, 'priorities' => $rules['priorities']],
            'rows' => $rows->take($limit)->map(fn ($row, $i) => ['rank' => $i + 1] + $row)->values(),
        ];
    }
}

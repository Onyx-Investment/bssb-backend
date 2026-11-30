<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\BiometricEnrolment;
use App\Models\CorrectionRequest;
use App\Models\DuplicateFlag;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /** Headline figures, scoped to the officer's LGAs. Also feeds the executive dashboard. */
    public function stats(Request $r)
    {
        $lgas = $r->user()->scopedLgaIds();
        $students = Student::query()->inLgas($lgas);
        $apps = Application::query()->whereHas('student', fn ($s) => $s->inLgas($lgas));

        $funnel = [
            ['stage' => 'On register', 'count' => (clone $students)->where('source', Student::SOURCE_LEGACY)->count()],
            ['stage' => 'Claimed or registered', 'count' => (clone $students)->whereNotNull('user_id')->count()],
            ['stage' => 'Applications submitted', 'count' => (clone $apps)->whereNotNull('submitted_at')->count()],
            ['stage' => 'Biometrics enrolled', 'count' => BiometricEnrolment::whereIn('status', ['enrolled', 'enrolled_with_exception'])->whereHas('student', fn ($s) => $s->inLgas($lgas))->count()],
            ['stage' => 'Verified', 'count' => (clone $apps)->whereIn('status', ['verified', 'eligible', 'ineligible', 'assessed', 'shortlisted', 'selected', 'reserve', 'approved', 'awarded'])->count()],
            ['stage' => 'Eligible', 'count' => (clone $apps)->whereIn('status', ['eligible', 'assessed', 'shortlisted', 'selected', 'reserve', 'approved', 'awarded'])->count()],
        ];

        $byLga = DB::table('lgas')
            ->leftJoin('students', fn ($j) => $j->on('students.lga_id', '=', 'lgas.id')->whereNull('students.deleted_at'))
            ->leftJoin('applications', 'applications.student_id', '=', 'students.id')
            ->when($lgas !== null, fn ($q) => $q->whereIn('lgas.id', $lgas))
            ->groupBy('lgas.id', 'lgas.name')->orderBy('lgas.name')
            ->selectRaw("lgas.id, lgas.name,
                count(distinct case when students.source = 'legacy_import' then students.id end) as on_register,
                count(distinct case when students.user_id is not null then students.id end) as accounts,
                count(distinct case when applications.submitted_at is not null then applications.id end) as submitted,
                count(distinct case when applications.status in ('eligible','assessed','shortlisted','selected','reserve','approved','awarded') then applications.id end) as eligible")
            ->get();

        return [
            'funnel' => $funnel,
            'applications_by_status' => (clone $apps)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'by_gender' => (clone $students)->whereNotNull('user_id')->selectRaw("coalesce(gender,'unknown') g, count(*) c")->groupBy('g')->pluck('c', 'g'),
            'by_lga' => $byLga,
            'by_institution' => DB::table('admission_records')->join('institutions', 'institutions.id', '=', 'admission_records.institution_id')
                ->join('applications', 'applications.student_id', '=', 'admission_records.student_id')
                ->whereNotNull('applications.submitted_at')
                ->selectRaw('institutions.name, count(*) c')->groupBy('institutions.name')->orderByDesc('c')->limit(15)->get(),
            'by_jamb_band' => DB::table('jamb_records')->join('applications', 'applications.student_id', '=', 'jamb_records.student_id')
                ->whereNotNull('applications.submitted_at')
                ->selectRaw("case when jamb_records.score >= 300 then '300+' when jamb_records.score >= 250 then '250-299' when jamb_records.score >= 200 then '200-249' when jamb_records.score >= 180 then '180-199' else 'Below 180' end band, count(*) c")
                ->groupBy('band')->pluck('c', 'band'),
            'workload' => [
                'awaiting_verification' => (clone $apps)->where('status', 'under_verification')->count(),
                'mine' => (clone $apps)->where('status', 'under_verification')->where('assigned_officer_id', $r->user()->id)->count(),
                'corrections_pending' => CorrectionRequest::whereIn('status', ['pending', 'awaiting_supervisor'])->whereHas('student', fn ($s) => $s->inLgas($lgas))->count(),
                'duplicates_open' => DuplicateFlag::where('status', 'open')->count(),
                'face_flags' => (clone $students)->whereHas('faceCaptures', fn ($f) => $f->where('is_current', true)->where('match_band', 'flag'))->count(),
            ],
        ];
    }

    public function audit(Request $r)
    {
        return AuditLog::with('user:id,name')
            ->when($r->action, fn ($q) => $q->where('action', 'like', $r->action.'%'))
            ->when($r->user_id, fn ($q) => $q->where('user_id', $r->user_id))
            ->latest()->paginate(50);
    }
}

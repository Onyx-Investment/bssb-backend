<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Student;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Everyone who has registered, claimed a record or started an application. */
class ApplicantController extends Controller
{
    /** Every status an application reaches after all checks are verified. */
    public const VERIFIED = ['verified', 'eligible', 'ineligible', 'assessed', 'shortlisted', 'selected', 'reserve', 'approved', 'awarded'];

    private function query(Request $r): Builder
    {
        $status = $r->status;

        return Student::query()
            ->inLgas($r->user()->scopedLgaIds())
            ->where(fn ($q) => $q->whereNotNull('user_id')->orWhereHas('applications'))
            ->when($r->lga_id, fn ($q) => $q->where('lga_id', $r->lga_id))
            ->when($r->source, fn ($q) => $q->where('source', $r->source))
            ->when($status === 'not_started', fn ($q) => $q->whereDoesntHave('applications'))
            ->when($status === 'verified_any', fn ($q) => $q->whereHas('applications', fn ($a) => $a->whereIn('status', self::VERIFIED)))
            ->when($status && ! in_array($status, ['not_started', 'verified_any'], true), fn ($q) => $q->whereHas('applications', fn ($a) => $a->where('status', $status)))
            ->when($r->channel, fn ($q) => $q->whereHas('applications', fn ($a) => $a->where('channel', $r->channel)))
            ->when($r->biometrics === 'enrolled', fn ($q) => $q->whereHas('enrolment', fn ($e) => $e->whereIn('status', ['enrolled', 'enrolled_with_exception'])))
            ->when($r->biometrics === 'not_enrolled', fn ($q) => $q->whereDoesntHave('enrolment', fn ($e) => $e->whereIn('status', ['enrolled', 'enrolled_with_exception'])))
            ->when($r->from, fn ($q) => $q->whereHas('applications', fn ($a) => $a->whereDate('submitted_at', '>=', $r->from)))
            ->when($r->to, fn ($q) => $q->whereHas('applications', fn ($a) => $a->whereDate('submitted_at', '<=', $r->to)))
            ->search($r->q);
    }

    public function index(Request $r)
    {
        $page = $this->query($r)
            ->with(['lga:id,name', 'latestApplication.assistedBy:id,name', 'enrolment:id,student_id,status', 'jambRecords:id,student_id,reg_no,score', 'scholarshipAdmission.institution:id,name,acronym'])
            ->orderByDesc('updated_at')
            ->paginate(min((int) $r->input('per_page', 25), 100));

        $page->getCollection()->transform(fn (Student $s) => [
            'id' => $s->id,
            'full_name' => $s->full_name,
            'payment_stop' => \App\Services\PaymentStopService::of($s),
            'gender' => $s->gender,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'lga' => $s->lga?->name,
            'phone' => $s->phone,
            'source' => $s->source,
            'has_account' => (bool) $s->user_id,
            'jamb_reg_no' => $s->jambRecords->first()?->reg_no,
            'jamb_score' => $s->jambRecords->first()?->score,
            'institution' => $s->scholarshipAdmission?->institution?->acronym ?? $s->scholarshipAdmission?->institution?->name,
            'application' => $s->latestApplication ? [
                'id' => $s->latestApplication->id,
                'reference' => $s->latestApplication->reference,
                'status' => $s->latestApplication->status,
                'channel' => $s->latestApplication->channel,
                'assisted_by' => $s->latestApplication->assistedBy?->name,
                'steps_done' => count($s->latestApplication->completed_steps ?? []),
                'submitted_at' => $s->latestApplication->submitted_at,
                'verified_at' => $s->latestApplication->verified_at,
            ] : null,
            'biometrics' => $s->enrolment?->status,
            'updated_at' => $s->updated_at,
        ]);

        return $page;
    }

    public function summary(Request $r)
    {
        $lgas = $r->user()->scopedLgaIds();
        $apps = Application::query()->whereHas('student', fn ($s) => $s->inLgas($lgas));

        return [
            'registered' => Student::query()->inLgas($lgas)->where(fn ($q) => $q->whereNotNull('user_id')->orWhereHas('applications'))->count(),
            'by_status' => (clone $apps)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'by_channel' => (clone $apps)->selectRaw('channel, count(*) c')->groupBy('channel')->pluck('c', 'channel'),
        ];
    }

    public function export(Request $r)
    {
        $rows = $this->query($r)->with(['lga:id,name', 'latestApplication', 'enrolment:id,student_id,status', 'jambRecords:id,student_id,reg_no,score', 'scholarshipAdmission.institution:id,name', 'scholarshipAdmission.course:id,name'])->orderBy('surname');
        Audit::log('applicants.exported', null, ['filters' => $r->except('token')]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reference', 'Surname', 'First name', 'Other names', 'Gender', 'Date of birth', 'LGA', 'Phone', 'JAMB reg no', 'JAMB score', 'Institution', 'Course', 'Status', 'Channel', 'Submitted', 'Biometrics', 'Source']);
            $rows->chunk(1000, function ($chunk) use ($out) {
                foreach ($chunk as $s) {
                    $a = $s->latestApplication;
                    fputcsv($out, [$a?->reference, $s->surname, $s->first_name, $s->other_names, $s->gender, $s->date_of_birth?->toDateString(), $s->lga?->name, $s->phone,
                        $s->jambRecords->first()?->reg_no, $s->jambRecords->first()?->score, $s->scholarshipAdmission?->institution?->name, $s->scholarshipAdmission?->course?->name,
                        $a?->status ?? 'not started', $a?->channel, $a?->submitted_at?->toDateTimeString(), $s->enrolment?->status ?? 'not enrolled', $s->source]);
                }
            });
            fclose($out);
        }, 'applicants_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv']);
    }
}

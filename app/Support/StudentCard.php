<?php

namespace App\Support;

use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;

/**
 * A student's details for confirming who they are before opening their record: shown in a modal when an
 * officer finds a student by search (Biometric capture) or by fingerprint (Screening).
 */
class StudentCard
{
    /** Relations to eager-load before calling make(). */
    public static function with(Builder $q): Builder
    {
        return $q->with([
            'lga:id,name', 'ward:id,name', 'jambRecords:id,student_id,reg_no,exam_year', 'ssceRecords:id,student_id,exam_body,exam_number,exam_year',
            'latestApplication:applications.id,applications.student_id,applications.reference,applications.status',
            'enrolment:id,student_id,status', 'appointments' => fn ($a) => $a->with('centre:id,name')->latest()->limit(1),
        ]);
    }

    public static function make(Student $s): array
    {
        $sign = fn (string $route) => \App\Support\FileUrl::temporary($route, now()->addMinutes(15), ['student' => $s->id]);
        $x = $s->ssceRecords->first();
        $a = $s->appointments->first();

        return [
            'id' => $s->id,
            'full_name' => $s->full_name,
            'gender' => $s->gender,
            'lga' => $s->lga?->name,
            'ward' => $s->ward?->name,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'phone' => $s->phone,
            'record_status' => $s->record_status,
            'payment_stop' => \App\Services\PaymentStopService::of($s),
            'jamb_reg_no' => $s->jambRecords->first()?->reg_no,
            'exam' => $x ? trim("{$x->exam_body} {$x->exam_number} ({$x->exam_year})") : null,
            'photo_url' => match (true) {
                (bool) $s->passport_photo_path => $sign('files.passport'),
                (bool) $s->legacy_photo_path => $sign('files.legacy'),
                default => null,
            },
            'application' => $s->latestApplication?->only(['id', 'reference', 'status']),
            'appointment' => $a ? ['centre' => $a->centre?->name, 'date' => $a->appointment_date->toDateString(), 'slot' => $a->slot, 'status' => $a->status] : null,
            'biometrics' => $s->enrolment?->status,
        ];
    }
}

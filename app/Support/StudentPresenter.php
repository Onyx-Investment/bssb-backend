<?php

namespace App\Support;

use App\Models\Student;

/** One consistent JSON shape for a student's record, used by both portals. */
class StudentPresenter
{
    public static function profile(Student $s): array
    {
        $s->loadMissing(['lga:id,name', 'ward:id,name', 'guardians', 'jambRecords', 'ssceRecords', 'admissionRecords.institution:id,name,type,country', 'admissionRecords.course:id,name,faculty,department,duration_years']);

        return [
            'id' => $s->id,
            'source' => $s->source,
            'record_status' => $s->record_status,
            'surname' => $s->surname,
            'first_name' => $s->first_name,
            'other_names' => $s->other_names,
            'full_name' => $s->full_name,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'age' => $s->age,
            'gender' => $s->gender,
            'nin_masked' => $s->nin_masked,
            'has_nin' => (bool) $s->nin,
            'phone' => $s->phone,
            'email' => $s->email,
            'state_of_origin' => $s->state_of_origin,
            'lga_id' => $s->lga_id,
            'lga' => $s->lga?->name,
            'ward_id' => $s->ward_id,
            'ward' => $s->ward?->name ?? $s->ward_name,
            'community' => $s->community,
            'residential_address' => $s->residential_address,
            'school_name' => $s->school_name,
            'school_graduation_year' => $s->school_graduation_year,
            'locked_fields' => $s->locked_fields ?? [],
            'has_legacy_photo' => (bool) $s->legacy_photo_path,
            'guardians' => $s->guardians->map->only(['id', 'name', 'relationship', 'phone', 'email', 'occupation', 'address']),
            'jamb_records' => $s->jambRecords->map->only(['id', 'reg_no', 'exam_year', 'score', 'subjects', 'first_choice_institution', 'first_choice_institution_id', 'first_choice_course', 'second_choice_institution', 'second_choice_institution_id', 'second_choice_course']),
            'ssce_records' => $s->ssceRecords->map->only(['id', 'exam_body', 'exam_year', 'exam_number', 'exam_type', 'subjects']),
            'admission' => ($a = $s->admissionRecords->firstWhere('is_scholarship_admission', true)) ? [
                'id' => $a->id,
                'institution_id' => $a->institution_id,
                'institution' => $a->institution?->name,
                'institution_type' => $a->institution?->type,
                'institution_country' => $a->institution?->country,
                'course_id' => $a->course_id,
                'course' => $a->course?->name,
                'faculty' => $a->faculty ?? $a->course?->faculty,
                'department' => $a->department ?? $a->course?->department,
                'duration_years' => $a->course?->duration_years,
                'admission_session' => $a->admission_session,
                'admission_type' => $a->admission_type,
                'jamb_admission_number' => $a->jamb_admission_number,
                'acceptance_status' => $a->acceptance_status,
                'school_id_number' => $a->school_id_number,
                'current_level' => $a->current_level,
            ] : null,
            'claimed_at' => $s->claimed_at,
        ];
    }

    public static function documents(Student $s, bool $withUrls = false): array
    {
        return $s->documents()->with('type:id,code,name,verified_by_check')->latest()->get()->map(function ($d) use ($withUrls) {
            $row = [
                'id' => $d->id,
                'type_id' => $d->document_type_id,
                'type_code' => $d->type->code,
                'type' => $d->type->name,
                'check' => $d->type->verified_by_check,
                'original_name' => $d->original_name,
                'mime' => $d->mime,
                'size' => $d->size,
                'metadata' => $d->metadata,
                'status' => $d->status,
                'review_reason' => $d->review_reason,
                'uploaded_at' => $d->created_at,
            ];
            if ($withUrls) {
                Audit::access('document', $d->id, 'url');
                $row['url'] = $d->signedUrl();
            }

            return $row;
        })->all();
    }

    /** Live photos (with liveness and match scores), the passport photograph and the register photo, as short-lived links. */
    public static function photos(Student $s): array
    {
        $sign = fn (string $route, array $params) => \Illuminate\Support\Facades\URL::temporarySignedRoute($route, now()->addMinutes(10), $params);
        $photos = [];
        foreach (['application', 'centre'] as $ctx) {
            if ($f = $s->currentFace($ctx)->first()) {
                Audit::access('face_capture', $f->id);
                $photos[] = ['kind' => $ctx === 'application' ? 'Earlier online photo' : 'Live photo (screening)', 'url' => $sign('files.face', ['capture' => $f->id])]
                    + $f->only(['id', 'liveness_passed', 'liveness_score', 'match_passport_score', 'match_legacy_score', 'match_reference_score', 'match_band', 'created_at', 'client_signals']);
            }
        }
        if ($s->passport_photo_path) {
            $photos[] = ['kind' => 'Passport photograph', 'url' => $sign('files.passport', ['student' => $s->id])];
        }
        if ($s->legacy_photo_path) {
            $photos[] = ['kind' => 'Register photo', 'url' => $sign('files.legacy', ['student' => $s->id])];
        }

        return $photos;
    }
}

<?php

namespace App\Services;

use App\Models\ScholarshipProgramme;
use App\Models\SecondaryPupil;
use App\Models\SecondaryPupilDocument;
use App\Models\User;
use App\Support\Audit;
use App\Support\ReferenceGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Governor's secondary school scholarship for students from indigent homes.
 * An officer enrols the student (or a spreadsheet upload does) with the household's circumstances and a letter confirming need.
 * The student is screened at a centre and every verification check is decided; then a different senior officer approves.
 * Approved students are paid through payment rounds, to the school, the parent or guardian, or the student's own account.
 */
class SecondaryService
{
    public function programme(): ScholarshipProgramme
    {
        return ScholarshipProgramme::active('secondary')
            ?? throw ValidationException::withMessages(['programme' => 'There is no active secondary school programme. Turn one on in Settings → Programme and rules.']);
    }

    public function nominate(array $data, User $by): SecondaryPupil
    {
        $p = $this->programme();
        $this->guardDuplicate($data);
        $pupil = SecondaryPupil::create($data + [
            'reference' => sprintf('%s-SEC/%d/%06d', config('bsguss.reference_prefix'), $p->year, ReferenceGenerator::next("secondary:{$p->year}")),
            'scholarship_programme_id' => $p->id,
            'status' => 'nominated',
            'nominated_by' => $by->id,
        ]);
        Audit::log('secondary.nominated', $pupil);

        return $pupil;
    }

    /** The same child at the same school, or the same name and date of birth, is refused. */
    public function guardDuplicate(array $data, ?int $ignoreId = null): void
    {
        $dup = SecondaryPupil::where('surname', $data['surname'])->where('first_name', $data['first_name'])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereNotIn('status', ['withdrawn'])
            ->where(fn ($q) => $q->where('secondary_school_id', $data['secondary_school_id'])
                ->when($data['date_of_birth'] ?? null, fn ($w) => $w->orWhereDate('date_of_birth', $data['date_of_birth'])))
            ->first();
        if ($dup) {
            throw ValidationException::withMessages(['surname' => "This student looks already enrolled ({$dup->reference}, {$dup->full_name}). Open that record instead."]);
        }
    }

    public function update(SecondaryPupil $pupil, array $data): SecondaryPupil
    {
        if (! in_array($pupil->status, ['nominated', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'An approved student\'s details can only be changed by withdrawing and enrolling again.']);
        }
        $this->guardDuplicate($data + ['secondary_school_id' => $pupil->secondary_school_id], $pupil->id);
        $pupil->update($data + ($pupil->status === 'rejected' ? ['status' => 'nominated', 'decision_note' => null] : []));
        Audit::log('secondary.updated', $pupil);

        return $pupil;
    }

    public function addDocument(SecondaryPupil $pupil, string $kind, UploadedFile $file, User $by): SecondaryPupilDocument
    {
        $path = $file->storeAs("secondary/{$pupil->id}", $kind.'_'.uniqid().'.'.strtolower($file->getClientOriginalExtension()), 'local');
        if ($kind !== 'other') {
            $pupil->documents()->where('kind', $kind)->get()->each->delete();
        }
        $doc = $pupil->documents()->create(['kind' => $kind, 'path' => $path, 'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $by->id]);
        if ($kind === 'passport') {
            $pupil->update(['photo_path' => $path]);
        }
        Audit::log('secondary.document_uploaded', $pupil, ['kind' => $kind]);

        return $doc;
    }

    /** @return string[] what still stops approval */
    public function approvalBlockers(SecondaryPupil $pupil): array
    {
        $b = [];
        if (! $pupil->documents->contains('kind', 'indigence_letter')) {
            $b[] = 'Letter confirming need is not uploaded';
        }
        if (empty($pupil->indigence_reasons)) {
            $b[] = 'No reason for need is given';
        }
        if (! $pupil->school?->active) {
            $b[] = 'The school is not active';
        }
        foreach ($pupil->checkList() as $c) {
            if ($c['status'] !== 'verified') {
                $b[] = $c['label'].': '.($c['status'] === 'query' ? 'needs attention' : 'not verified yet');
            }
        }

        return $b;
    }

    public function approve(SecondaryPupil $pupil, User $by, ?string $note): void
    {
        if ($pupil->status !== 'nominated') {
            throw ValidationException::withMessages(['status' => 'Only a student waiting for approval can be approved.']);
        }
        $own = $pupil->nominated_by === $by->id;
        if ($own && ! $by->canApproveOwn()) {
            throw ValidationException::withMessages(['status' => 'You enrolled this student, so another senior officer must approve.']);
        }
        if ($blockers = $this->approvalBlockers($pupil->loadMissing('documents', 'school'))) {
            throw ValidationException::withMessages(['status' => 'Cannot approve yet: '.implode('; ', $blockers).'.']);
        }
        $pupil->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'decision_note' => $note]);
        Audit::log('secondary.approved', $pupil, ['note' => $note] + ($own ? ['self_approved' => true] : []));
    }

    public function reject(SecondaryPupil $pupil, User $by, string $reason): void
    {
        if ($pupil->status !== 'nominated') {
            throw ValidationException::withMessages(['status' => 'Only a student waiting for approval can be turned down.']);
        }
        $pupil->update(['status' => 'rejected', 'decision_note' => $reason, 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::log('secondary.rejected', $pupil, ['reason' => $reason]);
    }

    /** Stops future payments (left school, moved away, no longer in need). Payments already scheduled or paid are not touched. */
    public function withdraw(SecondaryPupil $pupil, User $by, string $reason): void
    {
        $pupil->update(['status' => 'withdrawn', 'decision_note' => $reason]);
        $pupil->payments()->whereIn('status', ['pending', 'verified', 'failed'])->update(['status' => 'held', 'note' => 'Student withdrawn: '.$reason]);
        Audit::log('secondary.withdrawn', $pupil, ['reason' => $reason, 'by' => $by->id]);
    }

    /** Stores a check decision (used by officers, and by screening for the Screening check). */
    public function recordCheck(SecondaryPupil $pupil, string $type, string $status, ?string $reason, User $by): void
    {
        $checks = $pupil->checks ?? [];
        $checks[$type] = ['status' => $status, 'reason' => $reason, 'by' => $by->id, 'by_name' => $by->name, 'at' => now()->toIso8601String()];
        $pupil->update(['checks' => $checks]);
        Audit::log('secondary.check', $pupil, ['type' => $type, 'status' => $status]);
    }

    /** An officer decides a check. Screening is set by the screening itself. */
    public function setCheck(SecondaryPupil $pupil, string $type, string $status, ?string $reason, User $by): void
    {
        if (! array_key_exists($type, SecondaryPupil::CHECKS) || $type === 'screening') {
            throw ValidationException::withMessages(['type' => 'This check is set by the screening at the centre.']);
        }
        if (! in_array($pupil->status, ['nominated', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'Checks can only be changed before the student is approved.']);
        }
        if ($status === 'query' && ! $reason) {
            throw ValidationException::withMessages(['reason' => 'Say what needs attention.']);
        }
        if ($type === 'household' && $status === 'verified' && ! $pupil->documents()->where('kind', 'indigence_letter')->exists()) {
            throw ValidationException::withMessages(['status' => 'Upload the letter confirming need before verifying the household.']);
        }
        if ($type === 'account' && $status === 'verified' && ($missing = $this->missingAccount($pupil))) {
            throw ValidationException::withMessages(['status' => $missing]);
        }
        $this->recordCheck($pupil, $type, $status, $reason, $by);
    }

    /** The recipient the student's own setting points to (a student without a setting is checked against the school). */
    public function missingAccount(SecondaryPupil $pupil): ?string
    {
        $pupil->loadMissing('school', 'ownAccount');

        return match ($pupil->pay_to ?? 'school') {
            'school' => $pupil->school?->hasBankAccount() ? null : 'The school has no bank account yet. Finance adds it under Secondary → Schools.',
            'guardian' => $pupil->hasBankAccount() ? null : 'Add the parent or guardian\'s bank account first.',
            'student' => ($pupil->ownAccount?->hasBankAccount() || $pupil->hasBankAccount()) ? null : 'Add the student\'s own bank account, or the parent or guardian\'s.',
            default => null,
        };
    }

    public function setPayTo(SecondaryPupil $pupil, ?string $payTo, User $by): void
    {
        $pupil->update(['pay_to' => $payTo]);
        Audit::log('secondary.pay_to', $pupil, ['pay_to' => $payTo, 'by' => $by->id]);
        app(FinanceService::class)->refreshSecondaryPayees($pupil);
    }
}

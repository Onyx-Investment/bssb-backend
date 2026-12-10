<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Document;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a case's document reviews and its verification checks in step.
 *
 * Every document type belongs to one check (document_types.verified_by_check: identity, indigene,
 * jamb, ssce, admission). Bank account and biometrics have no documents.
 *
 * - Reviewing a document updates its check, when the officer may decide that check:
 *   all of the check's documents accepted -> check verified; "ask new file" -> check needs correction;
 *   document rejected -> check rejected (the document's note becomes the check's reason).
 *   An officer whose role cannot decide the check only records the document review; the check stays
 *   for an officer who can (e.g. the indigene officer for Indigene status).
 * - Verifying a check accepts its documents that nobody has reviewed yet. It is refused while a
 *   required document of that check is rejected or waiting for a new file.
 */
class DocumentCheckService
{
    /** Roles that may decide each check. Checks not listed: verification and indigene officers, supervisors. */
    private const ROLES = [
        'indigene' => ['indigene_officer', 'verification_officer', 'supervisor', 'super_admin'],
        'biometrics' => ['biometric_officer', 'supervisor', 'super_admin'],
    ];

    private const DEFAULT_ROLES = ['verification_officer', 'indigene_officer', 'supervisor', 'super_admin'];

    /** Application statuses in which checks are being decided. */
    private const REVIEWABLE = ['under_verification', 'needs_correction', 'verified', 'eligible', 'ineligible'];

    public function __construct(private ApplicationService $apps) {}

    public static function canDecide(User $user, string $check): bool
    {
        return $user->hasAnyRole(self::ROLES[$check] ?? self::DEFAULT_ROLES);
    }

    /**
     * The documents that make up a check for this application: each applicable document type with the
     * student's current upload (if any).
     *
     * @return Collection<int, array{type_id: int, code: string, name: string, required: bool, document: ?Document}>
     */
    public function documentsFor(Application $app, string $check): Collection
    {
        $student = $app->student;
        $docs = $student->documents()->get()->keyBy('document_type_id');

        return $this->apps->documentTypesFor($student, $app->programme)
            ->where('verified_by_check', $check)
            ->map(fn ($t) => ['type_id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'required' => (bool) $t->required, 'document' => $docs->get($t->id)])
            // Optional documents only count once the student has uploaded one.
            ->filter(fn ($row) => $row['required'] || $row['document'])
            ->values();
    }

    /**
     * Called after an officer reviews a document. Brings the document's check in line and says what
     * happened, for the officer's confirmation message.
     *
     * @return array{check: string, label: string, status: string, changed: bool, can_decide: bool, waiting: list<string>}|null
     */
    public function afterDocumentReview(Document $doc, User $officer): ?array
    {
        $check = $doc->type->verified_by_check;
        $app = $doc->application ?? $doc->student->latestApplication;
        if (! $check || ! $app || ! in_array($app->status, self::REVIEWABLE, true)) {
            return null;
        }
        $label = \App\Support\Checks::label($check);
        $current = $app->checks()->where('type', $check)->first();
        $before = $current->status ?? 'pending';
        $rows = $this->documentsFor($app, $check);
        $waiting = $rows->filter(fn ($r) => ($r['document']->status ?? null) !== 'verified')
            ->map(fn ($r) => $r['document'] ? $r['name'] : $r['name'].' (not uploaded)')->values()->all();
        $result = ['check' => $check, 'label' => $label, 'status' => $before, 'changed' => false, 'can_decide' => self::canDecide($officer, $check), 'waiting' => $waiting];

        if (! $result['can_decide']) {
            return $result;
        }

        $target = null;
        $reason = null;
        if ($doc->status === 'needs_correction') {
            [$target, $reason] = ['needs_correction', "{$doc->type->name}: {$doc->review_reason}"];
        } elseif ($doc->status === 'rejected') {
            [$target, $reason] = ['rejected', "{$doc->type->name}: {$doc->review_reason}"];
        } elseif (! $waiting && $check !== 'result') {
            // The Current result check passes only when an officer confirms the CGPA (Results page or the case).
            $target = 'verified';
        } elseif (in_array($before, ['needs_correction', 'rejected'], true)
            && ! $rows->contains(fn ($r) => in_array($r['document']->status ?? null, ['needs_correction', 'rejected'], true))) {
            // The problem document has been accepted; the check goes back to waiting for the rest.
            $this->apps->setCheckSystem($app, $check, 'pending', null, $officer);

            return ['status' => 'pending', 'changed' => true] + $result;
        }

        if ($target && ($target !== $before || $reason !== $current?->reason)) {
            $this->apps->setCheck($app, $check, $target, $reason, $officer);

            return ['status' => $target, 'changed' => $target !== $before] + $result;
        }

        return $result;
    }

    /**
     * Called before an officer verifies a check directly. Accepts the check's documents that are not
     * reviewed yet; refuses if a required document is rejected or waiting for a new file.
     *
     * @return int how many documents were accepted
     */
    public function beforeCheckVerified(Application $app, string $check, User $officer): int
    {
        $rows = $this->documentsFor($app, $check);
        $blocking = $rows->filter(fn ($r) => $r['required'] && in_array($r['document']->status ?? null, ['needs_correction', 'rejected'], true));
        if ($blocking->isNotEmpty()) {
            $names = $blocking->pluck('name')->join(', ', ' and ');
            throw ValidationException::withMessages(['status' => "Cannot verify: {$names} ".($blocking->count() === 1 ? 'was' : 'were').' not accepted. Accept the document or wait for the student\'s new file first.']);
        }

        $accepted = 0;
        foreach ($rows as $r) {
            if ($r['document'] && $r['document']->status === 'pending') {
                $r['document']->update(['status' => 'verified', 'review_reason' => null, 'reviewed_by' => $officer->id, 'reviewed_at' => now()]);
                Audit::log('document.verified', $r['document'], ['via_check' => $check]);
                $accepted++;
            }
        }

        return $accepted;
    }
}

<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CorrectionRequest;
use App\Models\Lga;
use App\Models\Student;
use App\Support\CorrectionFields;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrectionController extends Controller
{
    public function index(Request $r)
    {
        return CorrectionRequest::with(['student:id,surname,first_name,other_names,lga_id', 'student.lga:id,name', 'reviewer:id,name', 'requestedBy:id,name'])
            ->whereHas('student', fn ($s) => $s->inLgas($r->user()->scopedLgaIds()))
            ->when($r->status, fn ($q) => $q->where('status', $r->status), fn ($q) => $q->whereIn('status', ['pending', 'awaiting_supervisor']))
            ->latest()->paginate(25)
            ->through(fn ($c) => $c->toArray() + [
                'student_name' => $c->student->full_name,
                'requested_by' => $c->requestedBy?->name,
                'own_request' => $c->requested_by_user_id === $r->user()->id,
                'can_decide_own' => $r->user()->canApproveOwn(),
                'evidence_url' => $c->evidence ? tap($c->evidence->signedUrl(), fn () => Audit::access('document', $c->evidence_document_id)) : null,
            ]);
    }

    public function decide(Request $r, CorrectionRequest $correction)
    {
        $data = $r->validate(['decision' => 'required|in:approve,decline', 'note' => 'nullable|string|max:1000']);
        $user = $r->user();
        if (! in_array($correction->status, ['pending', 'awaiting_supervisor'], true)) {
            throw ValidationException::withMessages(['decision' => 'This request has already been decided.']);
        }
        // A change an officer asked for must be approved (or declined) by a different officer.
        $own = $correction->requested_by_user_id && $correction->requested_by_user_id === $user->id;
        if ($own && ! $user->canApproveOwn()) {
            throw ValidationException::withMessages(['decision' => 'You asked for this change, so another administrator must approve it.']);
        }
        if ($own) {
            Audit::log('correction.self_decided', $correction, ['decision' => $data['decision']]);
        }
        if ($data['decision'] === 'decline') {
            $correction->update(['status' => 'declined', 'review_note' => $data['note'] ?? null, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
            Audit::log('correction.declined', $correction);

            return $correction->fresh();
        }

        $sensitive = in_array($correction->field, ['surname', 'first_name', 'date_of_birth', 'lga_id', 'nin', 'jamb_reg_no'], true);
        // Officer-raised changes already had one person look at them, so the approver needs no further escalation.
        if ($sensitive && ! $user->hasAnyRole(['supervisor', 'super_admin'])) {
            $correction->update(['status' => 'awaiting_supervisor', 'review_note' => $data['note'] ?? null, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
            Audit::log('correction.escalated', $correction);

            return $correction->fresh();
        }

        DB::transaction(function () use ($correction, $user, $data) {
            $s = $correction->student;
            $v = $correction->new_value;
            match ($correction->field) {
                'jamb_reg_no' => $s->jambRecords()->first()?->update(['reg_no' => Normalizer::examNumber($v)]),
                'lga_id' => $s->update(['lga_id' => Lga::where('name', $v)->orWhere('id', $v)->value('id') ?? throw ValidationException::withMessages(['new_value' => 'Unknown LGA'])]),
                'date_of_birth' => $s->update(['date_of_birth' => Normalizer::date($v)]),
                'phone' => $s->update(['phone' => Normalizer::phone($v)]),
                'gender' => $s->update(['gender' => Normalizer::gender($v)]),
                'nin' => $s->update(['nin' => preg_replace('/\D/', '', $v)]),
                default => $s->update([$correction->field => Normalizer::name($v)]),
            };
            $correction->update(['status' => 'approved', 'review_note' => $data['note'] ?? $correction->review_note, 'approved_by' => $user->id,
                'reviewed_by' => $correction->reviewed_by ?? $user->id, 'reviewed_at' => $correction->reviewed_at ?? now()]);
        });
        Audit::log('correction.approved', $correction, ['field' => $correction->field]);

        return $correction->fresh();
    }

    /**
     * An officer proposes a change to a student's record (for example a misspelt name from the register).
     * Nothing changes until a different administrator approves it on the Correction requests page.
     */
    public function store(Request $r, Student $student)
    {
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($student->lga_id, $lgas), 403, 'This student is outside your LGA.');
        // One field (field + new_value) or several at once (changes: [{field, new_value}, …]) with one reason.
        $r->whenMissing('changes', fn () => $r->merge(['changes' => [['field' => $r->field, 'new_value' => $r->new_value]]]));
        $changes = is_array($r->changes) ? array_values($r->changes) : [];
        $r->merge(['changes' => $changes]);
        $data = $r->validate([
            'changes' => 'required|array|min:1|max:9',
            'changes.*.field' => 'required|distinct|in:'.implode(',', CorrectionFields::FIELDS),
            'reason' => 'required|string|max:1000',
        ] + CorrectionFields::changeRules($changes), ['changes.*.field.distinct' => 'Each field can only be changed once per request.'], CorrectionFields::attributes($changes));
        foreach ($data['changes'] as $i => $c) {
            if ($student->corrections()->where('field', $c['field'])->whereIn('status', ['pending', 'awaiting_supervisor'])->exists()) {
                throw ValidationException::withMessages(["changes.$i.field" => 'There is already a pending change for '.str_replace('_', ' ', $c['field']).'.']);
            }
        }
        $created = DB::transaction(fn () => collect($data['changes'])->map(function ($c) use ($student, $data, $r) {
            $old = $c['field'] === 'jamb_reg_no' ? $student->jambRecords()->value('reg_no')
                : ($c['field'] === 'lga_id' ? $student->lga?->name : ($c['field'] === 'nin' ? $student->nin_masked : (string) $student->{$c['field']}));
            $req = CorrectionRequest::create([
                'student_id' => $student->id,
                'requested_by_user_id' => $r->user()->id,
                'field' => $c['field'],
                'old_value' => $old,
                'new_value' => CorrectionFields::normalise($c['field'], (string) $c['new_value']),
                'reason' => $data['reason'],
            ]);
            Audit::log('correction.requested_by_officer', $req, ['field' => $c['field']]);

            return $req;
        }));

        return response()->json($created->count() === 1 ? $created->first() : $created->values(), 201);
    }

    /** Changes raised for one student, newest first, for their record page. */
    public function forStudent(Student $student)
    {
        return $student->corrections()->with(['requestedBy:id,name', 'reviewer:id,name'])->latest()->get()
            ->map(fn ($c) => $c->only(['id', 'field', 'old_value', 'new_value', 'reason', 'status', 'review_note', 'created_at']) + [
                'requested_by' => $c->requestedBy?->name ?? 'Student', 'reviewed_by' => $c->reviewer?->name,
            ]);
    }
}

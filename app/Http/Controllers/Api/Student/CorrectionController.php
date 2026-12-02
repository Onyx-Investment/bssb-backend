<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Appeal;
use App\Models\CorrectionRequest;
use App\Models\Document;
use App\Models\DocumentType;
use App\Services\DocumentService;
use App\Support\Audit;
use App\Support\CorrectionFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CorrectionController extends Controller
{
    public const FIELDS = CorrectionFields::FIELDS;

    public function index(Request $r)
    {
        return $r->user()->student->corrections()->latest()->get(['id', 'field', 'old_value', 'new_value', 'reason', 'status', 'review_note', 'created_at']);
    }

    /**
     * A request to change values that came from the imported register or can no longer be edited.
     * One field (field + new_value) or several at once (changes: [{field, new_value}, …]) sharing one reason and one supporting document.
     * Each change is reviewed on its own.
     */
    public function store(Request $r, DocumentService $docs)
    {
        $s = $r->user()->student;
        $r->whenMissing('changes', fn () => $r->merge(['changes' => [['field' => $r->field, 'new_value' => $r->new_value]]]));
        $changes = is_array($r->changes) ? array_values($r->changes) : [];
        $r->merge(['changes' => $changes]);
        $data = $r->validate([
            'changes' => 'required|array|min:1|max:9',
            'changes.*.field' => 'required|distinct|in:'.implode(',', CorrectionFields::FIELDS),
            'reason' => 'required|string|min:10|max:1000',
            'evidence' => 'nullable|file|max:2048|mimes:pdf,jpg,jpeg,png',
        ] + CorrectionFields::changeRules($changes), [
            'changes.*.field.distinct' => 'Each detail can only appear once in a request.',
            'reason.min' => 'Explain the reason in a few words.',
        ], CorrectionFields::attributes($changes));

        foreach ($data['changes'] as $i => $c) {
            if ($s->corrections()->where('field', $c['field'])->whereIn('status', ['pending', 'awaiting_supervisor'])->exists()) {
                throw ValidationException::withMessages(["changes.$i.field" => 'You already have a pending request for '.mb_strtolower(CorrectionFields::LABELS[$c['field']]).'.']);
            }
        }

        $evidenceId = null;
        if ($r->hasFile('evidence')) {
            $type = DocumentType::firstOrCreate(['code' => 'CORRECTION_EVIDENCE', 'scholarship_programme_id' => null], ['name' => 'Correction evidence', 'required' => false, 'active' => false]);
            $evidenceId = $docs->store($s, $type, $r->file('evidence'), [], null)->id;
        }
        $created = DB::transaction(fn () => collect($data['changes'])->map(function ($c) use ($s, $data, $evidenceId) {
            $old = $c['field'] === 'jamb_reg_no' ? $s->jambRecords()->value('reg_no')
                : ($c['field'] === 'lga_id' ? $s->lga?->name : ($c['field'] === 'nin' ? $s->nin_masked : (string) $s->{$c['field']}));
            $req = CorrectionRequest::create([
                'student_id' => $s->id,
                'field' => $c['field'],
                'old_value' => $old,
                'new_value' => CorrectionFields::normalise($c['field'], (string) $c['new_value']),
                'reason' => $data['reason'],
                'evidence_document_id' => $evidenceId,
            ]);
            Audit::log('correction.requested', $req, ['field' => $c['field']]);

            return $req;
        }));

        return response()->json(['requests' => $created, 'count' => $created->count()], 201);
    }

    public function appeal(Request $r)
    {
        $s = $r->user()->student;
        $r->validate(['grounds' => 'required|string|min:20|max:3000']);
        $app = Application::where('student_id', $s->id)->latest()->firstOrFail();
        if (! in_array($app->status, ['rejected', 'ineligible'], true)) {
            throw ValidationException::withMessages(['grounds' => 'You can only appeal a rejected or ineligible application.']);
        }
        if ($app->appeals()->where('status', 'open')->exists()) {
            throw ValidationException::withMessages(['grounds' => 'You already have an open appeal.']);
        }
        $appeal = Appeal::create(['application_id' => $app->id, 'grounds' => $r->grounds]);
        $app->transition('appealed', 'Applicant appealed');

        return response()->json($appeal, 201);
    }
}

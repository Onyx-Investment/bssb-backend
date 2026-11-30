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
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CorrectionController extends Controller
{
    public const FIELDS = ['surname', 'first_name', 'other_names', 'date_of_birth', 'gender', 'lga_id', 'nin', 'phone', 'jamb_reg_no'];

    public function index(Request $r)
    {
        return $r->user()->student->corrections()->latest()->get(['id', 'field', 'old_value', 'new_value', 'reason', 'status', 'review_note', 'created_at']);
    }

    /** A request to change a value that came from the imported register. */
    public function store(Request $r, DocumentService $docs)
    {
        $s = $r->user()->student;
        $data = $r->validate([
            'field' => 'required|in:'.implode(',', self::FIELDS),
            'new_value' => 'required|string|max:200',
            'reason' => 'required|string|max:1000',
            'evidence' => 'nullable|file|max:2048|mimes:pdf,jpg,jpeg,png',
        ]);
        if ($s->corrections()->where('field', $data['field'])->whereIn('status', ['pending', 'awaiting_supervisor'])->exists()) {
            throw ValidationException::withMessages(['field' => 'You already have a pending request for this field.']);
        }
        $old = $data['field'] === 'jamb_reg_no' ? $s->jambRecords()->value('reg_no')
            : ($data['field'] === 'lga_id' ? $s->lga?->name : ($data['field'] === 'nin' ? $s->nin_masked : (string) $s->{$data['field']}));

        $evidenceId = null;
        if ($r->hasFile('evidence')) {
            $type = DocumentType::firstOrCreate(['code' => 'CORRECTION_EVIDENCE', 'scholarship_programme_id' => null], ['name' => 'Correction evidence', 'required' => false, 'active' => false]);
            $evidenceId = $docs->store($s, $type, $r->file('evidence'), [], null)->id;
        }
        $req = CorrectionRequest::create([
            'student_id' => $s->id,
            'field' => $data['field'],
            'old_value' => $old,
            'new_value' => $data['new_value'],
            'reason' => $data['reason'],
            'evidence_document_id' => $evidenceId,
        ]);
        Audit::log('correction.requested', $req, ['field' => $data['field']]);

        return response()->json($req, 201);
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

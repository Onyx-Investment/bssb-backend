<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\DocumentType;
use App\Services\ApplicationService;
use App\Services\DocumentService;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DocumentController extends Controller
{
    public function __construct(protected DocumentService $docs, protected ApplicationService $apps) {}

    protected function student(Request $r): \App\Models\Student
    {
        return $r->user()->student;
    }

    protected function draft(Request $r, \App\Models\Student $s): \App\Models\Application
    {
        return $this->apps->draftFor($s);
    }

    public function index(Request $r)
    {
        return StudentPresenter::documents($this->student($r), true);
    }

    public function store(Request $r)
    {
        $s = $this->student($r);
        $app = $this->draft($r, $s);
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Your application is locked. Documents can only be changed if an officer asks for a correction.']);
        }
        $cfg = config('bsguss.documents');
        $r->validate([
            'document_type_id' => 'required|exists:document_types,id',
            'file' => 'required|file|max:'.$cfg['max_kb'].'|mimes:'.implode(',', $cfg['mimes']),
            'metadata' => 'nullable|array',
        ]);
        $type = DocumentType::findOrFail($r->document_type_id);
        $this->docs->store($s, $type, $r->file('file'), $r->input('metadata', []), $app->id);

        $requiredIds = $this->apps->documentTypesFor($s, $app->programme)->where('required', true)->pluck('id');
        if ($requiredIds->diff($s->documents()->pluck('document_type_id'))->isEmpty()) {
            $app->markStep('documents');
        }

        return StudentPresenter::documents($s, true);
    }

    public function destroy(Request $r, int $id)
    {
        $s = $this->student($r);
        $app = $this->draft($r, $s);
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Your application is locked.']);
        }
        $s->documents()->findOrFail($id)->delete();
        $app->update(['completed_steps' => array_values(array_diff($app->completed_steps ?? [], ['documents']))]);

        return StudentPresenter::documents($s, true);
    }
}

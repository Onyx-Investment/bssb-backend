<?php

namespace App\Http\Controllers\Api\Admin\Assisted;

use App\Http\Controllers\Api\Student\DocumentController as StudentDocumentController;
use App\Models\Application;
use App\Models\Student;
use Illuminate\Http\Request;

class DocumentController extends StudentDocumentController
{
    use ResolvesStudent;

    protected function draft(Request $r, Student $s): Application
    {
        return $this->apps->draftFor($s, $r->user());
    }
}

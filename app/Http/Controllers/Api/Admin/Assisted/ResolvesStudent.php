<?php

namespace App\Http\Controllers\Api\Admin\Assisted;

use App\Models\Student;
use App\Models\User;
use Illuminate\Http\Request;

/** Shared by the assisted-application controllers: the student comes from the URL, the officer is the user. */
trait ResolvesStudent
{
    protected function student(Request $r): Student
    {
        $student = Student::findOrFail($r->route('student'));
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($student->lga_id, $lgas), 403, 'This student is outside your LGA.');

        return $student;
    }

    protected function officer(Request $r): ?User
    {
        return $r->user();
    }
}

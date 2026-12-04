<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SecondaryPupil;
use App\Models\SecondarySchool;
use App\Models\Student;
use App\Services\Banking\BankAccountService;
use Illuminate\Http\Request;

/**
 * Looks an account up with the bank as staff type it (before saving), comparing the name on it with the
 * person or school it is for: a student, a secondary pupil's parent/guardian, a pupil's own account, or a school.
 */
class BankLookupController extends Controller
{
    public function __invoke(Request $r, BankAccountService $banks)
    {
        $data = $r->validate([
            'bank_code' => 'required|string|max:20',
            'account_number' => 'required|string|max:20',
            'owner' => 'required|in:student,guardian,pupil,school',
            'owner_id' => 'required|integer',
        ]);
        $student = null;
        $lgas = $r->user()->scopedLgaIds();
        switch ($data['owner']) {
            case 'student':
                $student = Student::findOrFail($data['owner_id']);
                abort_if($lgas !== null && ! in_array($student->lga_id, $lgas), 403, 'This student is outside your LGA.');
                $names = [$student->surname, $student->first_name, $student->other_names];
                break;
            case 'guardian':
            case 'pupil':
                $pupil = SecondaryPupil::findOrFail($data['owner_id']);
                abort_if($lgas !== null && ! in_array($pupil->lga_id, $lgas), 403, 'This student is outside your LGA.');
                $names = $data['owner'] === 'guardian' ? explode(' ', (string) $pupil->guardian_name) : [$pupil->surname, $pupil->first_name, $pupil->other_names];
                break;
            default:
                $names = BankAccountService::schoolNames(SecondarySchool::findOrFail($data['owner_id']));
        }

        // Staff may save an account in another name (it is flagged), so only "already used by another student" stops them.
        return $banks->preview($data['account_number'], $data['bank_code'], $names, false, $student);
    }
}

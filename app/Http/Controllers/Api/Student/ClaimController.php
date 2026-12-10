<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\RecordClaim;
use App\Models\Student;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Lets a student on the imported register take ownership of their record. */
class ClaimController extends Controller
{
    public function __construct(private OtpService $otp) {}

    private function find(Request $r): ?Student
    {
        $exam = Normalizer::examNumber($r->exam_number);
        $dob = Normalizer::date($r->date_of_birth);
        $surname = Normalizer::name($r->surname);
        if (! $exam || ! $dob || ! $surname) {
            return null;
        }

        return Student::where('source', Student::SOURCE_LEGACY)
            ->whereDate('date_of_birth', $dob)
            ->where('surname', $surname)
            ->where(fn ($q) => $q->whereHas('jambRecords', fn ($j) => $j->where('reg_no', $exam))
                ->orWhereHas('ssceRecords', fn ($s) => $s->where('exam_number', $exam)))
            ->first();
    }

    public function lookup(Request $r)
    {
        $r->validate(['exam_number' => 'required|string|max:30', 'date_of_birth' => 'required|date', 'surname' => 'required|string|max:80']);
        $student = $this->find($r);
        if (! $student) {
            throw ValidationException::withMessages(['exam_number' => 'No record matches these details. Check them, or register as a new applicant.']);
        }
        if ($student->user_id) {
            throw ValidationException::withMessages(['exam_number' => 'This record has already been activated. Log in, or visit a verification centre if this was not you.']);
        }
        if (! $student->phone) {
            return response()->json(['needs_assisted_claim' => true, 'message' => 'There is no phone number on your record. Visit a verification centre.'], 200);
        }
        $this->otp->send($student->phone, 'claim');

        return [
            'needs_assisted_claim' => false,
            'masked_phone' => substr($student->phone, 0, 7).'****'.substr($student->phone, -2),
            'message' => 'A code has been sent to the phone number on your record.',
        ];
    }

    public function verify(Request $r)
    {
        $r->validate(['exam_number' => 'required', 'date_of_birth' => 'required|date', 'surname' => 'required', 'code' => 'required|digits:6']);
        $student = $this->find($r);
        if (! $student || $student->user_id || ! $student->phone) {
            throw ValidationException::withMessages(['exam_number' => 'This record cannot be activated.']);
        }
        $this->otp->verify($student->phone, 'claim', $r->code);
        $token = Str::random(40);
        Cache::put("claim:$token", $student->id, now()->addMinutes(20));

        return [
            'claim_token' => $token,
            'student' => [
                'full_name' => $student->full_name,
                'lga' => $student->lga?->name,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
            ],
        ];
    }

    public function complete(Request $r)
    {
        $data = $r->validate([
            'claim_token' => 'required|string',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'email' => 'nullable|email|unique:users,email',
        ]);
        $studentId = Cache::pull("claim:{$data['claim_token']}");
        $student = $studentId ? Student::find($studentId) : null;
        if (! $student || $student->user_id) {
            throw ValidationException::withMessages(['claim_token' => 'Your claim session expired. Start again.']);
        }
        if (User::where('phone', $student->phone)->exists()) {
            throw ValidationException::withMessages(['claim_token' => 'An account already uses this phone number. Visit a verification centre for help.']);
        }

        $user = DB::transaction(function () use ($student, $data, $r) {
            $user = User::create([
                'name' => $student->surname.' '.$student->first_name,
                'phone' => $student->phone,
                'email' => $data['email'] ?? null,
                'type' => User::TYPE_STUDENT,
                'password' => $data['password'],
                'phone_verified_at' => now(),
            ]);
            $student->update(['user_id' => $user->id, 'record_status' => 'claimed', 'claimed_at' => now(), 'email' => $student->email ?? ($data['email'] ?? null)]);
            RecordClaim::create(['student_id' => $student->id, 'user_id' => $user->id, 'method' => 'otp', 'phone_used' => $student->phone, 'ip' => $r->ip()]);

            return $user;
        });
        Audit::log('student.claimed', $student, ['method' => 'otp']);
        // A record on the register of scholars: they continue their scholarship (they can change this while applying).
        \App\Http\Controllers\Api\AuthController::startApplication($student, 'existing');

        return response()->json([
            'token' => $user->createToken('student-portal', ['student'])->plainTextToken,
            'user' => $user->only(['id', 'name', 'phone', 'email', 'type']),
        ], 201);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Rules\ExamNumber;
use App\Rules\JambRegNo;
use App\Rules\NigerianPhone;
use App\Rules\PersonName;
use App\Rules\PlaceName;
use App\Http\Controllers\Controller;
use App\Models\JambRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\OtpService;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private OtpService $otp) {}

    private function phone(Request $r, string $key = 'phone'): string
    {
        $p = Normalizer::phone($r->input($key));
        if (! $p) {
            throw ValidationException::withMessages([$key => 'Enter a valid Nigerian mobile number.']);
        }

        return $p;
    }

    /** Step 1 of registration: send OTP. Redirects to claim if the JAMB number is already on the register. */
    public function registerStart(Request $r)
    {
        $r->validate(['phone' => ['required', new NigerianPhone], 'jamb_reg_no' => ['nullable', new JambRegNo]]);
        $phone = $this->phone($r);

        if ($jamb = Normalizer::examNumber($r->jamb_reg_no)) {
            $record = JambRecord::where('reg_no', $jamb)->with('student')->first();
            if ($record && $record->student?->source === Student::SOURCE_LEGACY && ! $record->student->user_id) {
                return response()->json(['redirect' => 'claim', 'message' => 'You are already on the scholarship register. Activate your record instead.'], 409);
            }
            if ($record) {
                throw ValidationException::withMessages(['jamb_reg_no' => 'This JAMB number is already linked to an account.']);
            }
        }
        if (User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => 'An account with this phone number already exists. Log in instead.']);
        }
        $this->otp->send($phone, 'register');

        return ['message' => 'Verification code sent', 'phone' => $phone];
    }

    public function register(Request $r)
    {
        $data = $r->validate([
            'phone' => ['required', new NigerianPhone],
            'code' => 'required|digits:6',
            'surname' => ['required', 'string', 'max:80', new PersonName],
            'first_name' => ['required', 'string', 'max:80', new PersonName],
            'other_names' => ['nullable', 'string', 'max:120', new PersonName],
            'email' => 'nullable|email|max:120|unique:users,email',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            // New applicant, or an existing scholar continuing their scholarship.
            'applicant_type' => 'nullable|in:new,existing',
        ]);
        $phone = $this->phone($r);
        if (User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => 'An account with this phone number already exists.']);
        }
        $this->otp->verify($phone, 'register', $data['code']);

        $user = User::create([
            'name' => Normalizer::name($data['surname'].' '.$data['first_name']),
            'phone' => $phone,
            'email' => $data['email'] ?? null,
            'type' => User::TYPE_STUDENT,
            'password' => $data['password'],
            'phone_verified_at' => now(),
        ]);
        $student = Student::create([
            'user_id' => $user->id,
            'source' => Student::SOURCE_SELF,
            'record_status' => 'claimed',
            'surname' => Normalizer::name($data['surname']),
            'first_name' => Normalizer::name($data['first_name']),
            'other_names' => Normalizer::name($data['other_names'] ?? null),
            'phone' => $phone,
            'email' => $data['email'] ?? null,
            'claimed_at' => now(),
        ]);
        Audit::log('student.registered', $student, ['applicant_type' => $data['applicant_type'] ?? 'new']);
        self::startApplication($student, $data['applicant_type'] ?? 'new');

        return response()->json($this->tokenResponse($user), 201);
    }

    public function login(Request $r)
    {
        $r->validate(['phone' => 'required|string', 'password' => 'required|string']);
        $user = User::where('phone', $this->phone($r))->where('type', User::TYPE_STUDENT)->first();
        if (! $user || ! Hash::check($r->password, $user->password)) {
            throw ValidationException::withMessages(['phone' => 'Phone number or password is not correct.']);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['phone' => 'This account has been disabled.']);
        }
        $user->update(['last_login_at' => now()]);

        return $this->tokenResponse($user);
    }

    public function forgotPassword(Request $r)
    {
        $r->validate(['phone' => 'required|string']);
        $phone = $this->phone($r);
        if (User::where('phone', $phone)->exists()) {
            $this->otp->send($phone, 'reset');
        }

        return ['message' => 'If the number has an account, a code has been sent.'];
    }

    public function resetPassword(Request $r)
    {
        $data = $r->validate([
            'phone' => 'required|string',
            'code' => 'required|digits:6',
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        $phone = $this->phone($r);
        $this->otp->verify($phone, 'reset', $data['code']);
        $user = User::where('phone', $phone)->firstOrFail();
        $user->update(['password' => $data['password']]);
        $user->tokens()->delete();

        return ['message' => 'Password updated. Log in with your new password.'];
    }

    public function me(Request $r)
    {
        $u = $r->user();

        return [
            'user' => $u->only(['id', 'name', 'phone', 'email', 'type']),
            'roles' => $u->getRoleNames(),
            'student_id' => $u->student?->id,
        ];
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return ['message' => 'Logged out'];
    }

    private function tokenResponse(User $user): array
    {
        return [
            'token' => $user->createToken('student-portal', ['student'])->plainTextToken,
            'user' => $user->only(['id', 'name', 'phone', 'email', 'type']),
        ];
    }

    /** Opens the student's application as new or existing, if a programme is open; they can change it until they submit. */
    public static function startApplication(Student $student, string $type): void
    {
        if (! \App\Models\ScholarshipProgramme::active('tertiary')) {
            return;
        }
        try {
            $app = app(\App\Services\ApplicationService::class)->draftFor($student);
            if ($app->isEditable() && $app->applicant_type !== $type) {
                $app->update(['applicant_type' => $type]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

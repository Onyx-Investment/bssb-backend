<?php

namespace App\Services\Banking;

use App\Models\Student;
use App\Models\StudentBankAccount;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Validation\ValidationException;

/**
 * Saves a student's bank account after checking it with Paystack.
 * A number the bank does not recognise is refused. A name that does not match the student is saved but flagged,
 * and the verification officer decides on the Bank account check, unless the super admin has switched off
 * "allow_name_mismatch" (Settings): then a student cannot save an account the bank does not confirm is in
 * their name. Staff entering an account for a student (centre, assisted application, disbursement desk)
 * can still save it, flagged as before.
 */
class BankAccountService
{
    public function __construct(private Paystack $paystack, private BankDirectory $banks) {}

    /** @return array{allow_name_mismatch: bool} */
    public static function settings(): array
    {
        $s = (array) Settings::get('bank_accounts', []);

        return ['allow_name_mismatch' => (bool) ($s['allow_name_mismatch'] ?? true)];
    }

    public static function saveSettings(bool $allowNameMismatch): array
    {
        Settings::put('bank_accounts', ['allow_name_mismatch' => $allowNameMismatch]);

        return self::settings();
    }

    /**
     * Checks an account before it is saved (as the number is typed): the name on it, how it compares with
     * the owner's names, and whether it can be saved. Throws a validation error for a number the bank does not know.
     *
     * @param  bool  $byStudent  the student entering their own account (the "own name only" setting applies)
     * @return array{account_name: ?string, name_check: string, name_check_label: string, message: ?string, allowed: bool, refusal: ?string}
     */
    public function preview(string $number, string $bankCode, array $names, bool $byStudent, ?Student $student = null): array
    {
        if (! $this->banks->name($bankCode)) {
            throw ValidationException::withMessages(['bank_code' => 'Choose the bank from the list.']);
        }
        $check = $this->lookup($number, $bankCode, $names);
        $refusal = null;
        if ($student && StudentBankAccount::where('account_number_hash', StudentBankAccount::hashNumber(self::normalise($number)))->where('student_id', '!=', $student->id)->exists()) {
            $refusal = 'This account is already used by another student. Each student needs an account in their own name.';
        } elseif ($byStudent && ! self::settings()['allow_name_mismatch'] && in_array($check['name_check'], ['partial', 'mismatch'], true)) {
            $refusal = "This account belongs to {$check['account_name']}, which does not match your name. Use a personal account in your own name.";
        }

        return $check + ['name_check_label' => StudentBankAccount::NAME_CHECK_LABELS[$check['name_check']] ?? $check['name_check'], 'allowed' => $refusal === null, 'refusal' => $refusal];
    }

    /** The words of a school's name worth comparing with its account name. */
    public static function schoolNames(\App\Models\SecondarySchool $school): array
    {
        $words = collect(preg_split('/\s+/', $school->name))->reject(fn ($w) => in_array(mb_strtoupper($w), ['GOVERNMENT', 'GOVT', 'SECONDARY', 'SCHOOL', 'DAY', 'JUNIOR', 'SENIOR', 'COLLEGE', 'GSS', 'GDSS', 'GJSS'], true))->values()->all();

        return $words ?: [$school->name];
    }

    /** @return array{account_name: ?string, name_check: string, message: ?string} */
    public function lookup(string $number, string $bankCode, array $names): array
    {
        $number = self::normalise($number);
        $res = $this->paystack->resolve($number, $bankCode);
        if ($res['status'] === 'invalid') {
            throw ValidationException::withMessages(['account_number' => $res['message']]);
        }
        if ($res['status'] === 'unavailable') {
            return ['account_name' => null, 'name_check' => 'unconfirmed', 'message' => $res['message']];
        }

        return ['account_name' => $res['account_name'], 'name_check' => NameMatch::check($res['account_name'], $names), 'message' => null];
    }

    public static function normalise(string $number): string
    {
        $number = preg_replace('/\D/', '', $number);
        if (strlen($number) !== 10) {
            throw ValidationException::withMessages(['account_number' => 'A NUBAN account number has 10 digits.']);
        }

        return $number;
    }

    /**
     * Saves an account onto a school or a pupil's guardian (HasBankAccount owners).
     * $unique: refuse an account already used by another row of the same table (schools); guardians may share one across siblings.
     */
    public function saveForOwner(\Illuminate\Database\Eloquent\Model $owner, array $data, array $names, bool $unique, ?User $by): array
    {
        $number = self::normalise($data['account_number']);
        $bankName = $this->banks->name($data['bank_code']);
        if (! $bankName) {
            throw ValidationException::withMessages(['bank_code' => 'Choose the bank from the list.']);
        }
        $hash = StudentBankAccount::hashNumber($number);
        if ($unique && $owner->newQuery()->where('account_number_hash', $hash)->whereKeyNot($owner->getKey())->exists()) {
            throw ValidationException::withMessages(['account_number' => 'This account is already recorded for another school.']);
        }
        $check = $this->lookup($number, $data['bank_code'], $names);
        $owner->fill([
            'bank_code' => $data['bank_code'], 'bank_name' => $bankName, 'account_number' => $number, 'account_last4' => substr($number, -4),
            'account_number_hash' => $hash, 'account_name' => mb_strtoupper(trim($check['account_name'] ?? ($data['account_name'] ?? ''))),
            'resolved_name' => $check['account_name'], 'name_check' => $check['name_check'], 'account_checked_at' => now(),
        ])->save();
        Audit::log('bank_account.saved', $owner, ['bank' => $bankName, 'last4' => substr($number, -4), 'name_check' => $check['name_check']]);

        return $owner->bankSummary() + ['message' => $check['message']];
    }

    public function saveForStudent(Student $student, array $data, ?User $by): StudentBankAccount
    {
        $number = self::normalise($data['account_number']);
        $bankName = $this->banks->name($data['bank_code']);
        if (! $bankName) {
            throw ValidationException::withMessages(['bank_code' => 'Choose the bank from the list.']);
        }
        $hash = StudentBankAccount::hashNumber($number);
        $other = StudentBankAccount::where('account_number_hash', $hash)->where('student_id', '!=', $student->id)->first();
        if ($other) {
            throw ValidationException::withMessages(['account_number' => 'This account is already used by another student. Each student needs an account in their own name.']);
        }
        $check = $this->lookup($number, $data['bank_code'], [$student->surname, $student->first_name, $student->other_names]);

        // Students entering their own account: refuse one in another name when the Board requires it.
        // ('partial' = only the surname or only a first name matches, typically a parent's account.)
        if (! $by && ! self::settings()['allow_name_mismatch'] && in_array($check['name_check'], ['partial', 'mismatch'], true)) {
            Audit::log('bank_account.refused_name', $student, ['bank' => $bankName, 'last4' => substr($number, -4), 'name_check' => $check['name_check']]);
            throw ValidationException::withMessages(['account_number' => "The bank says this account belongs to {$check['account_name']}, which does not match your name ({$student->full_name}). Use a personal account in your own name."]);
        }

        $acc = StudentBankAccount::updateOrCreate(['student_id' => $student->id], [
            'bank_code' => $data['bank_code'],
            'bank_name' => $bankName,
            'account_number' => $number,
            'account_last4' => substr($number, -4),
            'account_number_hash' => $hash,
            // The bank's own name wins over what was typed.
            'account_name' => mb_strtoupper(trim($check['account_name'] ?? ($data['account_name'] ?? ''))) ?: mb_strtoupper($student->full_name),
            'resolved_name' => $check['account_name'],
            'name_check' => $check['name_check'],
            'checked_at' => now(),
            'captured_by' => $by?->id,
        ]);
        Audit::log('bank_account.saved', $student, ['bank' => $acc->bank_name, 'last4' => $acc->account_last4, 'name_check' => $acc->name_check, 'by' => $by ? 'staff' : 'student']);

        return $acc;
    }
}

<?php

namespace App\Services\Import;

use App\Models\Lga;
use App\Models\SecondaryPupil;
use App\Models\SecondarySchool;
use App\Support\Normalizer;
use Carbon\Carbon;

/** Turns one raw row of a secondary school student upload into normalised fields, errors, warnings and a duplicate match. */
class SecondaryRowValidator
{
    public const SYNONYMS = [
        'surname' => ['surname', 'last name', 'lastname', 'family name'],
        'first_name' => ['first name', 'firstname', 'given name', 'forename'],
        'other_names' => ['other names', 'middle name', 'othername', 'other name'],
        'full_name' => ['full name', 'name', 'student name', 'names', 'pupil name'],
        'gender' => ['gender', 'sex'],
        'date_of_birth' => ['date of birth', 'dob', 'birth date', 'd o b'],
        'class_level' => ['class', 'class level', 'level', 'grade'],
        'admission_number' => ['admission number', 'admission no', 'adm no', 'reg no'],
        'school' => ['school', 'school name', 'name of school', 'secondary school'],
        'school_lga' => ['school lga', 'lga of school', 'school local government'],
        'lga' => ['lga', 'lga of origin', 'local government', 'state of origin lga'],
        'ward' => ['ward'],
        'community' => ['community', 'town', 'village'],
        'address' => ['address', 'home address', 'residential address'],
        'guardian_name' => ['parent name', 'guardian name', 'parent guardian', 'guardian', 'parent', 'parent guardian name'],
        'guardian_relationship' => ['relationship', 'relationship to student', 'relationship to pupil'],
        'guardian_phone' => ['parent phone', 'guardian phone', 'phone', 'phone number', 'gsm'],
        'guardian_occupation' => ['occupation', 'parent occupation', 'guardian occupation'],
        'household_size' => ['household size', 'family size', 'number in household', 'dependants'],
        'household_income' => ['income', 'monthly income', 'household income'],
        'reasons' => ['reason', 'reasons', 'category', 'need', 'indigence', 'status of parents'],
        'indigence_note' => ['note', 'notes', 'remark', 'remarks', 'comment'],
        'annual_fee' => ['fees', 'school fees', 'fee', 'annual fee'],
        'pay_to' => ['pay to', 'payment to', 'payee'],
    ];

    private array $schools;

    public function __construct()
    {
        $this->schools = SecondarySchool::where('active', true)->get(['id', 'name', 'lga_id'])
            ->groupBy(fn ($s) => Normalizer::key($s->name))->map(fn ($g) => $g->map->only(['id', 'lga_id'])->all())->all();
    }

    /** @return array{normalised: array, errors: ?array, warnings: ?array, status: string, duplicate_of_student_id: null} */
    public function validate(array $raw, array $map): array
    {
        $get = fn (string $f) => isset($map[$f]) && array_key_exists($map[$f], $raw) ? trim((string) ($raw[$map[$f]] instanceof \DateTimeInterface ? $raw[$map[$f]]->format('Y-m-d') : $raw[$map[$f]])) : null;
        $title = fn (?string $v) => $v ? mb_convert_case(trim(preg_replace('/\s+/', ' ', $v)), MB_CASE_TITLE) : null;
        $errors = $warnings = [];

        $n = ['surname' => $title($get('surname')), 'first_name' => $title($get('first_name')), 'other_names' => $title($get('other_names'))];
        if ((! $n['surname'] || ! $n['first_name']) && $get('full_name')) {
            $split = Normalizer::splitFullName($get('full_name'));
            $n['surname'] ??= $title($split['surname']);
            $n['first_name'] ??= $title($split['first_name']);
            $n['other_names'] ??= $title($split['other_names']);
        }
        foreach (['surname', 'first_name', 'other_names'] as $k) {
            if ($n[$k] && ! preg_match("/^\p{L}[\p{L}\p{M}\s'’.\-]*$/u", $n[$k])) {
                $errors[$k] = ucfirst(str_replace('_', ' ', $k))." '{$n[$k]}' has characters a name cannot have";
            }
        }
        $n['gender'] = Normalizer::gender($get('gender'));
        $n['date_of_birth'] = $get('date_of_birth') ? Normalizer::date($get('date_of_birth')) : null;
        $n['class_level'] = $this->classLevel($get('class_level'));
        $n['admission_number'] = $get('admission_number') ? strtoupper(preg_replace('/[^A-Za-z0-9\/\-]/', '', $get('admission_number'))) : null;
        $n['lga_id'] = Normalizer::lgaId($get('lga'));
        $schoolLga = $get('school_lga') ? Normalizer::lgaId($get('school_lga')) : null;
        $n['school_name'] = $get('school') ? trim(preg_replace('/\s+/', ' ', $get('school'))) : null; // as written: keeps acronyms like GSS
        [$n['school_id'], $n['school_lga_id']] = $this->school($n['school_name'], $schoolLga ?? $n['lga_id']);
        $n['ward_name'] = $title($get('ward'));
        $n['community'] = $title($get('community'));
        $n['address'] = $get('address') ?: null;
        $n['guardian_name'] = $title($get('guardian_name'));
        $n['guardian_relationship'] = $this->relationship($get('guardian_relationship'));
        $n['guardian_phone'] = Normalizer::phone($get('guardian_phone'));
        $n['guardian_occupation'] = $title($get('guardian_occupation'));
        $size = (int) preg_replace('/\D/', '', (string) $get('household_size'));
        $n['household_size'] = $size >= 1 && $size <= 60 ? $size : null;
        $n['household_income'] = $this->income($get('household_income'));
        [$n['indigence_reasons'], $other] = $this->reasons($get('reasons'));
        $n['indigence_note'] = trim(implode(' ', array_filter([$get('indigence_note'), $other ? "Reason given: {$other}" : null]))) ?: null;
        $fee = preg_replace('/[^\d.]/', '', (string) $get('annual_fee'));
        $n['annual_fee'] = $fee !== '' && is_numeric($fee) ? (float) $fee : null;
        $n['pay_to'] = $this->payTo($get('pay_to'));

        if (! $n['surname']) $errors['surname'] ??= 'Surname is missing';
        if (! $n['first_name']) $errors['first_name'] ??= 'First name is missing';
        if (! $n['gender']) $errors['gender'] = $get('gender') ? "Gender '{$get('gender')}' could not be read" : 'Gender is missing';
        if (! $n['class_level']) $errors['class_level'] = $get('class_level') ? "Class '{$get('class_level')}' is not JSS1 to SS3" : 'Class is missing';
        if (! $n['lga_id']) $errors['lga'] = $get('lga') ? "LGA '{$get('lga')}' is not one of the 20 Bauchi LGAs" : 'LGA of origin is missing';
        if (! $n['guardian_name']) $errors['guardian_name'] = 'Parent or guardian name is missing';
        if (! $n['school_name']) {
            $errors['school'] = 'School is missing';
        } elseif (! $n['school_id'] && ! $n['school_lga_id']) {
            $errors['school'] = "School '{$n['school_name']}' is not on the list, and its LGA is not known. Add the school's LGA column or add the school first";
        } elseif (! $n['school_id']) {
            $warnings['school'] = "New school '{$n['school_name']}' will be added in ".Lga::whereKey($n['school_lga_id'])->value('name');
        }

        if ($get('date_of_birth') && ! $n['date_of_birth']) $warnings['date_of_birth'] = "Date of birth '{$get('date_of_birth')}' could not be read";
        if ($n['date_of_birth'] && (($age = Carbon::parse($n['date_of_birth'])->age) < 8 || $age > 25)) $warnings['date_of_birth'] = "Age {$age} is unusual for secondary school";
        if ($get('guardian_phone') && ! $n['guardian_phone']) $warnings['guardian_phone'] = "Phone '{$get('guardian_phone')}' is not a Nigerian mobile number";
        if (! $n['indigence_reasons']) $warnings['reasons'] = 'No reason for need: add one on the student\'s record before approval';
        if (! $n['household_income']) $warnings['household_income'] = 'Household income missing: add it on the student\'s record';
        if ($get('pay_to') && ! $n['pay_to']) $warnings['pay_to'] = "Pay to '{$get('pay_to')}' not understood: the payment round decides";

        $dup = $errors ? null : $this->duplicate($n);
        if ($dup) {
            $warnings['duplicate'] = "Already enrolled: {$dup}";
        }

        return [
            'normalised' => $n,
            'errors' => $errors ?: null,
            'warnings' => $warnings ?: null,
            'status' => $errors ? 'error' : ($dup ? 'duplicate' : ($warnings ? 'warning' : 'valid')),
            'duplicate_of_student_id' => null,
        ];
    }

    private function classLevel(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $v));
        if (! preg_match('/^(JSS|JS|J|SSS|SS|S)([1-3])$/', $v, $m)) {
            return null;
        }

        return (str_starts_with($m[1], 'J') ? 'JSS' : 'SS').$m[2];
    }

    /** @return array{0: ?int, 1: ?int} school id (if on the list) and the LGA a new school would be added in */
    private function school(?string $name, ?int $lgaId): array
    {
        if (! $name) {
            return [null, null];
        }
        $hits = $this->schools[Normalizer::key($name)] ?? [];
        $hit = collect($hits)->firstWhere('lga_id', $lgaId) ?? (count($hits) === 1 ? $hits[0] : null);

        return [$hit['id'] ?? null, $hit ? $hit['lga_id'] : $lgaId];
    }

    private function relationship(?string $v): string
    {
        $v = strtolower((string) $v);

        return match (true) {
            str_contains($v, 'mother') || str_contains($v, 'mum') => 'mother',
            str_contains($v, 'father') || str_contains($v, 'dad') => 'father',
            str_contains($v, 'grand') => 'grandparent',
            str_contains($v, 'uncle') || str_contains($v, 'aunt') => 'uncle_aunt',
            str_contains($v, 'brother') || str_contains($v, 'sister') || str_contains($v, 'sibling') => 'sibling',
            default => 'guardian',
        };
    }

    private function income(?string $v): ?string
    {
        $t = strtolower((string) $v);
        if ($t === '') {
            return null;
        }
        if (preg_match('/\b(none|nil|no income|unemployed|zero)\b/', $t)) {
            return 'none';
        }
        $num = (float) preg_replace('/[^\d.]/', '', str_replace(['k', 'K'], '000', $t));
        if ($num <= 0) {
            return null;
        }

        return $num < 30000 ? 'below_30k' : ($num <= 70000 ? '30k_70k' : 'above_70k');
    }

    /** @return array{0: string[], 1: ?string} known reasons, and any text that did not match one */
    private function reasons(?string $v): array
    {
        $t = strtolower((string) $v);
        if ($t === '') {
            return [[], null];
        }
        $map = ['orphan' => ['orphan'], 'single_parent' => ['single', 'widow', 'father died', 'mother died', 'late father', 'late mother', 'lost'],
            'unemployed' => ['unemployed', 'no job', 'jobless'], 'disability' => ['disab', 'blind', 'deaf', 'physically'],
            'large_household' => ['large', 'many children', 'big family'], 'displaced' => ['idp', 'displaced', 'refugee']];
        $found = [];
        foreach ($map as $key => $words) {
            foreach ($words as $w) {
                if (str_contains($t, $w)) {
                    $found[] = $key;
                    break;
                }
            }
        }

        return $found ? [array_values(array_unique($found)), null] : [['other'], trim((string) $v)];
    }

    private function payTo(?string $v): ?string
    {
        $t = strtolower((string) $v);

        return match (true) {
            $t === '' => null,
            str_contains($t, 'school') => 'school',
            str_contains($t, 'parent') || str_contains($t, 'guardian') || str_contains($t, 'mother') || str_contains($t, 'father') => 'guardian',
            str_contains($t, 'student') || str_contains($t, 'self') || str_contains($t, 'pupil') || str_contains($t, 'own') => 'student',
            default => null,
        };
    }

    private function duplicate(array $n): ?string
    {
        $q = SecondaryPupil::where('surname', $n['surname'])->where('first_name', $n['first_name'])->where('status', '!=', 'withdrawn')
            ->where(fn ($w) => $w->when($n['school_id'], fn ($x) => $x->where('secondary_school_id', $n['school_id']))
                ->when($n['date_of_birth'], fn ($x) => $x->orWhereDate('date_of_birth', $n['date_of_birth'])));
        if (! $n['school_id'] && ! $n['date_of_birth']) {
            return null;
        }
        $p = $q->first();

        return $p ? "{$p->full_name} ({$p->reference})" : null;
    }
}

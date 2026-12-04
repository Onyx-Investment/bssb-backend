<?php

namespace App\Support;

use App\Models\Lga;
use App\Rules\JambRegNo;
use App\Rules\NigerianPhone;
use App\Rules\PersonName;

/** The fields a correction request may change, and how each new value is checked. Used by student and staff requests. */
class CorrectionFields
{
    public const FIELDS = ['surname', 'first_name', 'other_names', 'date_of_birth', 'gender', 'lga_id', 'nin', 'phone', 'jamb_reg_no'];

    public const LABELS = [
        'surname' => 'Surname', 'first_name' => 'First name', 'other_names' => 'Other names', 'date_of_birth' => 'Date of birth', 'gender' => 'Gender',
        'lga_id' => 'LGA of origin', 'nin' => 'NIN', 'phone' => 'Phone number', 'jamb_reg_no' => 'JAMB registration number',
    ];

    public static function rulesFor(string $field): array
    {
        return match ($field) {
            'surname', 'first_name', 'other_names' => ['required', 'string', 'max:80', new PersonName],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'after:-60 years', function ($a, $v, $fail) {
                $min = (int) config('bsguss.min_applicant_age');
                if (strtotime((string) $v) > strtotime("-$min years")) {
                    $fail("The student must be at least $min years old.");
                }
            }],
            'gender' => ['required', 'in:male,female'],
            'lga_id' => ['required', function ($a, $v, $fail) {
                if (! Lga::where('name', $v)->orWhere('id', $v)->exists()) {
                    $fail('Choose an LGA from the list.');
                }
            }],
            'nin' => ['required', 'digits:11'],
            'phone' => ['required', new NigerianPhone],
            'jamb_reg_no' => ['required', new JambRegNo],
            default => ['required', 'string', 'max:200'],
        };
    }

    /** Validation rules for changes[i].new_value, keyed by attribute, for the fields submitted. */
    public static function changeRules(array $changes): array
    {
        $rules = [];
        foreach ($changes as $i => $c) {
            if (is_array($c) && in_array($c['field'] ?? null, self::FIELDS, true)) {
                $rules["changes.$i.new_value"] = self::rulesFor($c['field']);
            }
        }

        return $rules;
    }

    public static function attributes(array $changes): array
    {
        $a = [];
        foreach ($changes as $i => $c) {
            $a["changes.$i.new_value"] = 'new '.mb_strtolower(self::LABELS[$c['field'] ?? ''] ?? 'value');
        }

        return $a;
    }

    /** Store values in a standard form: names in capitals, LGA as its name, numbers without spaces. */
    public static function normalise(string $field, string $value): string
    {
        $v = trim(preg_replace('/\s+/', ' ', $value));

        return match ($field) {
            'surname', 'first_name', 'other_names' => mb_strtoupper($v),
            'lga_id' => Lga::where('name', $v)->orWhere('id', $v)->value('name') ?? $v,
            'phone' => Normalizer::phone($v) ?? $v,
            'jamb_reg_no' => strtoupper(str_replace(' ', '', $v)),
            'nin' => preg_replace('/\D/', '', $v),
            default => $v,
        };
    }
}

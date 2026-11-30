<?php

namespace App\Services\Import;

use App\Models\Institution;
use App\Models\JambRecord;
use App\Models\SsceRecord;
use App\Models\Student;
use App\Support\Hasher;
use App\Support\Normalizer;
use Carbon\Carbon;

/** Turns one raw legacy row into normalised fields, errors, warnings and a duplicate match. */
class RowValidator
{
    private array $institutionIndex;
    private array $lgasWithWards;

    public function __construct()
    {
        $this->lgasWithWards = \App\Models\Ward::query()->distinct()->pluck('lga_id')->flip()->map(fn () => true)->all();
        $this->institutionIndex = Institution::all()->flatMap(fn ($i) => [
            Normalizer::key($i->name) => $i->id,
            ...($i->acronym ? [Normalizer::key($i->acronym) => $i->id] : []),
        ])->all();
    }

    /** @return array{normalised: array, errors: array, warnings: array, status: string, duplicate_of_student_id: ?int} */
    public function validate(array $raw, array $columnMap): array
    {
        $get = fn (string $f) => isset($columnMap[$f]) && array_key_exists($columnMap[$f], $raw) ? $raw[$columnMap[$f]] : null;
        $errors = [];
        $warnings = [];

        $n = [
            'surname' => Normalizer::name($get('surname')),
            'first_name' => Normalizer::name($get('first_name')),
            'other_names' => Normalizer::name($get('other_names')),
        ];
        if ((! $n['surname'] || ! $n['first_name']) && $get('full_name')) {
            $split = Normalizer::splitFullName($get('full_name'));
            $n['surname'] ??= $split['surname'];
            $n['first_name'] ??= $split['first_name'];
            $n['other_names'] ??= $split['other_names'];
        }

        $rawDob = $get('date_of_birth');
        $n['date_of_birth'] = Normalizer::date($rawDob);
        $n['gender'] = Normalizer::gender($get('gender'));
        $rawPhone = $get('phone');
        $n['phone'] = Normalizer::phone($rawPhone);
        $n['email'] = filter_var(trim((string) $get('email')), FILTER_VALIDATE_EMAIL) ?: null;
        $nin = preg_replace('/\D/', '', (string) $get('nin'));
        $n['nin'] = strlen($nin) === 11 ? $nin : null;
        $rawLga = $get('lga');
        $n['lga_id'] = Normalizer::lgaId($rawLga);
        $n['ward_id'] = Normalizer::wardId($n['lga_id'], $get('ward'));
        $n['ward_raw'] = Normalizer::name($get('ward'));
        $n['community'] = Normalizer::name($get('community'));
        $n['residential_address'] = trim((string) $get('residential_address')) ?: null;
        $n['school_name'] = Normalizer::name($get('school_name'));
        $n['school_graduation_year'] = $this->year($get('school_graduation_year'));
        $n['jamb_reg_no'] = Normalizer::examNumber($get('jamb_reg_no'));
        $n['jamb_year'] = $this->year($get('jamb_year'));
        $score = $get('jamb_score');
        $n['jamb_score'] = is_numeric($score) ? (int) $score : null;
        $body = strtoupper(trim((string) $get('ssce_body')));
        $n['ssce_body'] = in_array($body, ['WAEC', 'NECO', 'NABTEB'], true) ? $body : null;
        $n['ssce_year'] = $this->year($get('ssce_year'));
        $n['ssce_exam_number'] = Normalizer::examNumber($get('ssce_exam_number'));
        $inst = $get('institution');
        $n['institution_id'] = $inst ? ($this->institutionIndex[Normalizer::key($inst)] ?? null) : null;
        $n['institution_raw'] = trim((string) $inst) ?: null;
        $n['course_raw'] = Normalizer::name($get('course'));
        $n['guardian_name'] = Normalizer::name($get('guardian_name'));
        $n['guardian_phone'] = Normalizer::phone($get('guardian_phone'));

        // Errors block the row from being committed.
        if (! $n['surname']) $errors['surname'] = 'Surname is missing';
        if (! $n['first_name']) $errors['first_name'] = 'First name is missing';
        if (! $n['date_of_birth']) {
            $errors['date_of_birth'] = $rawDob ? "Date of birth '{$this->str($rawDob)}' could not be read" : 'Date of birth is missing';
        }
        if (! $n['lga_id']) {
            $errors['lga'] = $rawLga ? "LGA '{$rawLga}' is not one of the 20 Bauchi LGAs" : 'LGA is missing';
        }

        // Warnings are committed but shown to officers.
        if (! $n['phone']) $warnings['phone'] = $rawPhone ? "Phone '{$rawPhone}' is not a valid Nigerian mobile number" : 'No phone number: student will need an assisted claim';
        if (! $n['gender']) $warnings['gender'] = 'Gender missing or unreadable';
        if ($n['date_of_birth']) {
            $age = Carbon::parse($n['date_of_birth'])->age;
            if ($age < config('bsguss.import.min_age') || $age > config('bsguss.import.max_age')) {
                $warnings['date_of_birth'] = "Age {$age} is outside the expected range";
            }
        }
        // Only warn when this LGA's official ward list has been loaded (bsguss:import-wards).
        if ($get('ward') && ! $n['ward_id'] && $n['lga_id'] && ($this->lgasWithWards[$n['lga_id']] ?? false)) $warnings['ward'] = 'Ward not found in the ward list';
        if ($n['jamb_reg_no'] && ! preg_match('/^\d{8,12}[A-Z]{2}$/', $n['jamb_reg_no'])) $warnings['jamb_reg_no'] = 'JAMB number has an unusual format';
        if (! $n['jamb_reg_no'] && ! $n['ssce_exam_number']) $warnings['jamb_reg_no'] = 'No JAMB or SSCE number: student cannot self-claim online';
        if ($n['institution_raw'] && ! $n['institution_id']) $warnings['institution'] = 'Institution not on the approved list';
        if ($get('nin') && ! $n['nin']) $warnings['nin'] = 'NIN must be 11 digits';

        $dup = $errors ? null : $this->findExistingDuplicate($n);
        $status = $errors ? 'error' : ($dup ? 'duplicate' : ($warnings ? 'warning' : 'valid'));
        if ($dup) {
            $warnings['duplicate'] = "Matches existing student #{$dup['id']} by {$dup['by']}";
        }

        return [
            'normalised' => $n,
            'errors' => $errors ?: null,
            'warnings' => $warnings ?: null,
            'status' => $status,
            'duplicate_of_student_id' => $dup['id'] ?? null,
        ];
    }

    /** Checks students already in the system (from earlier batches or self-registration). */
    public function findExistingDuplicate(array $n): ?array
    {
        if ($n['jamb_reg_no'] && ($id = JambRecord::where('reg_no', $n['jamb_reg_no'])->value('student_id'))) {
            return ['id' => $id, 'by' => 'JAMB number'];
        }
        if ($n['nin'] && ($id = Student::where('nin_hash', Hasher::make($n['nin']))->value('id'))) {
            return ['id' => $id, 'by' => 'NIN'];
        }
        if ($n['ssce_exam_number'] && ($id = SsceRecord::where('exam_number', $n['ssce_exam_number'])->when($n['ssce_body'], fn ($q) => $q->where('exam_body', $n['ssce_body']))->value('student_id'))) {
            return ['id' => $id, 'by' => 'SSCE exam number'];
        }
        // Same date of birth and LGA narrows it to a handful of people; compare names in PHP so this
        // works on any database. Word order is ignored ("MUSA AISHA" = "AISHA MUSA").
        $target = $this->nameKey($n['surname'].' '.$n['first_name']);
        $threshold = config('bsguss.import.fuzzy_name_threshold') * 100;
        $candidates = Student::query()->whereDate('date_of_birth', $n['date_of_birth'])->where('lga_id', $n['lga_id'])
            ->limit(200)->get(['id', 'surname', 'first_name']);
        foreach ($candidates as $c) {
            similar_text($target, $this->nameKey($c->surname.' '.$c->first_name), $pct);
            if ($pct >= $threshold) {
                return ['id' => $c->id, 'by' => 'name, date of birth and LGA'];
            }
        }

        return null;
    }

    /** Upper-case name words without punctuation, sorted so word order does not matter. */
    private function nameKey(string $name): string
    {
        $parts = array_filter(array_map([Normalizer::class, 'key'], preg_split('/[\s\-]+/', $name)));
        sort($parts);

        return implode(' ', $parts);
    }

    private function year(mixed $v): ?int
    {
        $v = (int) preg_replace('/\D/', '', (string) $v);

        return $v >= 1990 && $v <= 2100 ? $v : null;
    }

    private function str(mixed $v): string
    {
        return $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (string) $v;
    }
}

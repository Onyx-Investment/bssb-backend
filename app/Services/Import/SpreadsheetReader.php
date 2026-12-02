<?php

namespace App\Services\Import;

use Generator;
use OpenSpout\Reader\Common\Creator\ReaderFactory;

/** Streams rows from CSV/XLSX/ODS so 25,000+ rows never sit in memory at once. */
class SpreadsheetReader
{
    /** @return string[] */
    public static function headers(string $path): array
    {
        foreach (self::rows($path, true) as $row) {
            return array_map(fn ($h) => trim((string) $h), $row);
        }

        return [];
    }

    /**
     * Yields every row as a plain array of cell values (first sheet only).
     * With $includeHeader false the header row is skipped.
     */
    public static function rows(string $path, bool $includeHeader = false): Generator
    {
        $reader = ReaderFactory::createFromFile($path);
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $first = true;
                foreach ($sheet->getRowIterator() as $row) {
                    $values = $row->toArray();
                    if ($first) {
                        $first = false;
                        if (! $includeHeader) {
                            continue;
                        }
                    }
                    if (count(array_filter($values, fn ($v) => $v !== null && $v !== '')) === 0) {
                        continue;
                    }
                    yield $values;
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
    }

    /** Suggests a column map by fuzzy matching header names to system fields. */
    public static function suggestMapping(array $headers, ?array $custom = null): array
    {
        $synonyms = $custom ?? [
            'surname' => ['surname', 'last name', 'lastname', 'family name'],
            'first_name' => ['first name', 'firstname', 'given name', 'forename'],
            'other_names' => ['other names', 'middle name', 'othername', 'other name', 'middlename'],
            'full_name' => ['full name', 'name', 'student name', 'candidate name', 'names'],
            'date_of_birth' => ['date of birth', 'dob', 'birth date', 'd.o.b', 'birthdate'],
            'gender' => ['gender', 'sex'],
            'phone' => ['phone', 'phone number', 'gsm', 'mobile', 'telephone', 'phone no'],
            'email' => ['email', 'e-mail', 'email address'],
            'nin' => ['nin', 'national identification number', 'nimc'],
            'lga' => ['lga', 'lga of origin', 'local government', 'l.g.a'],
            'ward' => ['ward'],
            'community' => ['community', 'town', 'village'],
            'residential_address' => ['address', 'residential address', 'home address'],
            'school_name' => ['school', 'school name', 'secondary school', 'name of school'],
            'school_graduation_year' => ['graduation year', 'year of graduation', 'year completed'],
            'jamb_reg_no' => ['jamb reg no', 'jamb number', 'jamb registration number', 'utme reg no', 'jamb no', 'reg no'],
            'jamb_year' => ['jamb year', 'utme year'],
            'jamb_score' => ['jamb score', 'utme score', 'score'],
            'ssce_body' => ['exam body', 'ssce body', 'examination body'],
            'ssce_year' => ['ssce year', 'exam year', 'waec year'],
            'ssce_exam_number' => ['exam number', 'ssce number', 'waec number', 'neco number', 'exam no'],
            'institution' => ['institution', 'university', 'school admitted'],
            'course' => ['course', 'course of study', 'programme'],
            'guardian_name' => ['parent name', 'guardian name', 'parent/guardian', 'guardian'],
            'guardian_phone' => ['parent phone', 'guardian phone', 'parent gsm'],
        ];
        $norm = fn ($s) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));
        $map = [];
        foreach ($synonyms as $field => $names) {
            foreach ($headers as $h) {
                if (in_array($norm($h), array_map($norm, $names), true) && ! in_array($h, $map, true)) {
                    $map[$field] = $h;
                    break;
                }
            }
        }
        if (isset($map['surname'], $map['first_name'])) {
            unset($map['full_name']);
        }

        return $map;
    }
}

<?php

namespace App\Services;

use App\Models\Institution;
use App\Support\Normalizer;
use Illuminate\Support\Facades\DB;

/**
 * Loads the national list of universities, polytechnics and colleges of education
 * (database/data/institutions.php). Safe to run again: existing records are matched by
 * name, former name or acronym and updated, never duplicated. Approval set by admins is kept.
 */
class InstitutionCatalogue
{
    /** @return array{created: int, updated: int} */
    public function sync(): array
    {
        $data = require database_path('data/institutions.php');
        $renames = [];
        foreach ($data['renames'] ?? [] as $old => $new) {
            $renames[Normalizer::key($old)] = $new;
        }

        $existing = Institution::all();
        // Exact names first: two records can share a normalised name (e.g. "Federal University, Kashere"
        // and a hand-added "Federal University Kashere"); the exact one must win, or the other would be
        // renamed onto it and break the unique name.
        $byName = $existing->keyBy('name');
        $byKey = $existing->keyBy(fn ($i) => Normalizer::key($i->name));
        $byAcronym = $existing->filter(fn ($i) => $i->acronym)->keyBy(fn ($i) => $i->category.'|'.strtoupper($i->acronym));
        // Old names in the database that the catalogue now lists under a new name.
        foreach ($existing as $i) {
            if (isset($renames[Normalizer::key($i->name)])) {
                $byKey->put(Normalizer::key($renames[Normalizer::key($i->name)]), $i);
            }
        }

        $created = $updated = 0;
        DB::transaction(function () use ($data, $byName, $byKey, $byAcronym, &$created, &$updated) {
            foreach (['university', 'polytechnic', 'college_of_education'] as $category) {
                foreach ($data[$category] ?? [] as $ownership => $rows) {
                    foreach ($rows as $row) {
                        [$name, $state] = $row;
                        $acronym = $row[2] ?? null;
                        $match = $byName->get($name)
                            ?? $byKey->get(Normalizer::key($name))
                            ?? ($acronym ? $byAcronym->get($category.'|'.strtoupper($acronym)) : null)
                            ?? $byKey->get(Normalizer::key(strtok($name, ',')));
                        $attrs = ['name' => $name, 'type' => $ownership, 'category' => $category, 'state' => $state];
                        // Never rename a record onto a name another record already has.
                        if ($match && $match->name !== $name && ($owner = $byName->get($name)) && $owner->id !== $match->id) {
                            $match = $owner;
                        }
                        if ($match) {
                            $match->fill($attrs + ['acronym' => $match->acronym ?: $acronym]);
                            if ($match->isDirty()) {
                                $match->save();
                                $updated++;
                            }
                            $byKey->put(Normalizer::key($name), $match);
                            $byName->put($name, $match);
                        } else {
                            $new = Institution::create($attrs + ['acronym' => $acronym, 'approved' => true]);
                            $byKey->put(Normalizer::key($name), $new);
                            $byName->put($name, $new);
                            $created++;
                        }
                    }
                }
            }
        });

        return ['created' => $created, 'updated' => $updated];
    }

    /** Adds any ward from database/data/wards.php that is not already on file. Returns how many were added. */
    public static function syncWards(): int
    {
        $added = 0;
        foreach (require database_path('data/wards.php') as $code => $wards) {
            $lga = \App\Models\Lga::where('code', $code)->first();
            if (! $lga) {
                continue;
            }
            $have = \App\Models\Ward::where('lga_id', $lga->id)->pluck('name')->map(fn ($n) => Normalizer::key($n))->all();
            foreach ($wards as $name) {
                if (! in_array(Normalizer::key($name), $have, true)) {
                    \App\Models\Ward::create(['lga_id' => $lga->id, 'name' => $name]);
                    $have[] = Normalizer::key($name);
                    $added++;
                }
            }
        }

        return $added;
    }
}

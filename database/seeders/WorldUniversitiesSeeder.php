<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Universities abroad, from the open "university-domains-list" (Hipo, MIT licence): about 10,000 universities
 * in 200 countries, Nigeria left out (Nigerian institutions come from the catalogue). They are loaded as
 * not pre-approved: the Board approves the ones on its list in Settings → Institutions → Universities abroad.
 * Safe to run again: universities already on the list are left as they are.
 *
 *   php artisan db:seed --class=WorldUniversitiesSeeder
 */
class WorldUniversitiesSeeder extends Seeder
{
    public function run(): void
    {
        $file = database_path('data/world_universities.csv');
        // The name column is unique without regard to case or accents ("Andrés" = "Andres"), so compare the same way.
        $key = fn (string $n) => mb_strtolower(\Illuminate\Support\Str::ascii(trim($n)));
        $have = DB::table('institutions')->pluck('name')->map($key)->flip();
        // Universities abroad already loaded, by name and country, so running the seeder again adds nothing twice.
        $loaded = DB::table('institutions')->whereNotNull('country')->get(['name', 'country'])->mapWithKeys(fn ($i) => [$key($i->name).'|'.$i->country => true]);
        $fh = fopen($file, 'r');
        fgetcsv($fh); // header
        $now = now();
        $batch = [];
        $added = 0;
        while (($row = fgetcsv($fh)) !== false) {
            [$name, $country, $code, $web] = array_pad($row, 4, null);
            if (! $name) {
                continue;
            }
            $alt = "{$name} ({$country})";
            if (isset($loaded[$key($name).'|'.$country]) || isset($loaded[$key($alt).'|'.$country])) {
                continue;
            }
            if (isset($have[$key($name)])) {
                // Same name as a Nigerian institution or a university elsewhere: keep the name unique with the country.
                if (isset($have[$key($alt)])) {
                    continue;
                }
                $name = $alt;
            }
            $have[$key($name)] = true;
            $loaded[$key($name).'|'.$country] = true;
            $batch[] = ['name' => $name, 'type' => 'foreign', 'category' => 'university', 'state' => null, 'country' => $country,
                'country_code' => $code, 'website' => $web ?: null, 'approved' => false, 'created_at' => $now, 'updated_at' => $now];
            if (count($batch) === 500) {
                DB::table('institutions')->insert($batch);
                $added += count($batch);
                $batch = [];
            }
        }
        fclose($fh);
        if ($batch) {
            DB::table('institutions')->insert($batch);
            $added += count($batch);
        }
        $this->command?->info("Universities abroad added: {$added}");
    }
}

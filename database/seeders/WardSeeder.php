<?php

namespace Database\Seeders;

use App\Models\Lga;
use App\Models\Ward;
use App\Services\InstitutionCatalogue;
use Illuminate\Database\Seeder;

/**
 * Bauchi State's 212 wards (INEC registration areas) for the 20 LGAs, from database/data/wards.php.
 *
 *   php artisan db:seed --class=WardSeeder
 *
 * Safe to run any time: it only adds wards that are missing (names are compared ignoring case and
 * punctuation) and never changes or removes wards already in use on student records. The LGAs must
 * exist first; DatabaseSeeder creates them.
 */
class WardSeeder extends Seeder
{
    public function run(): void
    {
        $codes = array_keys(require database_path('data/wards.php'));
        $missing = array_values(array_diff($codes, Lga::whereIn('code', $codes)->pluck('code')->all()));
        if ($missing) {
            $this->command?->warn('No LGA with code '.implode(', ', $missing).': run php artisan db:seed first. Their wards were skipped.');
        }

        $added = InstitutionCatalogue::syncWards();
        $this->command?->info("Wards: {$added} added, ".Ward::count().' in total.');
    }
}

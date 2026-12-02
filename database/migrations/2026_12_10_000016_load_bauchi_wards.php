<?php

use App\Services\InstitutionCatalogue;
use Illuminate\Database\Migrations\Migration;

/**
 * Makes sure every database has Bauchi State's 212 wards (INEC registration areas, 20 LGAs),
 * so ward fields are dropdowns filtered by LGA. Adds only wards that are missing; nothing is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        InstitutionCatalogue::syncWards();
    }

    public function down(): void
    {
        // Wards may be in use on student records; they are not removed.
    }
};

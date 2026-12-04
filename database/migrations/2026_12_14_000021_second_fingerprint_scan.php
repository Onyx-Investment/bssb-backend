<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each finger is scanned twice at enrolment (the second scan must match the first). Both are kept and both are
 * searched, so a later scan placed a little differently still finds the student.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fingerprint_templates', fn (Blueprint $t) => $t->mediumText('template_2')->nullable()->after('template'));
        Schema::table('secondary_fingerprints', fn (Blueprint $t) => $t->mediumText('template_2')->nullable()->after('template'));
    }

    public function down(): void
    {
        Schema::table('fingerprint_templates', fn (Blueprint $t) => $t->dropColumn('template_2'));
        Schema::table('secondary_fingerprints', fn (Blueprint $t) => $t->dropColumn('template_2'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The tertiary scheme is called the Tertiary Scholarship Scheme (it covers polytechnics and colleges of education too). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('scholarship_programmes')->where('name', 'like', '%University Scholarship Scheme%')
            ->update(['name' => DB::raw("REPLACE(name, 'University Scholarship Scheme', 'Tertiary Scholarship Scheme')")]);
    }

    public function down(): void
    {
        DB::table('scholarship_programmes')->where('name', 'like', '%Tertiary Scholarship Scheme%')
            ->update(['name' => DB::raw("REPLACE(name, 'Tertiary Scholarship Scheme', 'University Scholarship Scheme')")]);
    }
};

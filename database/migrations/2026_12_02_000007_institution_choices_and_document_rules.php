<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // JAMB first and second choice institutions, picked from the institution list.
        Schema::table('jamb_records', function (Blueprint $t) {
            $t->foreignId('first_choice_institution_id')->nullable()->after('first_choice_institution')->constrained('institutions')->nullOnDelete();
            $t->string('second_choice_institution')->nullable()->after('first_choice_course');
            $t->foreignId('second_choice_institution_id')->nullable()->after('second_choice_institution')->constrained('institutions')->nullOnDelete();
            $t->string('second_choice_course')->nullable()->after('second_choice_institution_id');
        });

        // Admin-initiated corrections need a second admin to approve them.
        Schema::table('correction_requests', function (Blueprint $t) {
            $t->foreignId('requested_by_user_id')->nullable()->after('student_id')->constrained('users')->nullOnDelete();
        });

        // The indigene letter is no longer checked against the chairman in office.
        $letter = DB::table('document_types')->where('code', 'LGA_INDIGENE_LETTER')->first();
        if ($letter && $letter->metadata_schema) {
            $schema = array_values(array_filter(json_decode($letter->metadata_schema, true) ?: [], fn ($f) => ($f['key'] ?? null) !== 'chairman_name'));
            DB::table('document_types')->where('id', $letter->id)->update(['metadata_schema' => json_encode($schema)]);
        }
        DB::table('document_types')->whereIn('code', ['STATE_INDIGENE_CERT', 'TESTIMONIAL'])->update(['required' => false]);
        // Polytechnics and colleges of education are covered too.
        DB::table('document_types')->where('code', 'ADMISSION_LETTER')->where('name', 'University admission letter')->update(['name' => 'Admission letter']);

        // Which kinds of institution the scheme covers. Admins switch these on and off in Settings.
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'institution_categories'],
            ['value' => json_encode(['university' => true, 'polytechnic' => true, 'college_of_education' => true]), 'updated_at' => now(), 'created_at' => now()]
        );
    }

    public function down(): void
    {
        Schema::table('correction_requests', fn (Blueprint $t) => $t->dropConstrainedForeignId('requested_by_user_id'));
        Schema::table('jamb_records', function (Blueprint $t) {
            $t->dropConstrainedForeignId('first_choice_institution_id');
            $t->dropConstrainedForeignId('second_choice_institution_id');
            $t->dropColumn(['second_choice_institution', 'second_choice_course']);
        });
    }
};

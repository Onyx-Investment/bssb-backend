<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Graduation and payment stoppage: each award has a final session, worked out from the course (tertiary)
 * or the class (secondary). An officer can set it by hand (extension, repeated year, leaving early).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $t) {
            $t->string('final_session', 9)->nullable()->after('status'); // set by hand; null = worked out
            $t->string('final_session_note', 500)->nullable()->after('final_session');
            $t->foreignId('final_session_set_by')->nullable()->after('final_session_note')->constrained('users')->nullOnDelete();
            $t->timestamp('final_session_set_at')->nullable()->after('final_session_set_by');
        });
        Schema::table('secondary_pupils', function (Blueprint $t) {
            $t->string('class_session', 9)->nullable()->after('class_level'); // the session the recorded class applies to
            $t->string('final_session', 9)->nullable()->after('class_session');
            $t->string('final_session_note', 500)->nullable()->after('final_session');
            $t->foreignId('final_session_set_by')->nullable()->after('final_session_note')->constrained('users')->nullOnDelete();
            $t->timestamp('final_session_set_at')->nullable()->after('final_session_set_by');
        });
        // Existing secondary students: their class was recorded for their programme's session.
        DB::table('secondary_pupils')->whereNull('class_session')->update([
            'class_session' => DB::raw('(select session from scholarship_programmes where scholarship_programmes.id = secondary_pupils.scholarship_programme_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('secondary_pupils', function (Blueprint $t) {
            $t->dropConstrainedForeignId('final_session_set_by');
            $t->dropColumn(['class_session', 'final_session', 'final_session_note', 'final_session_set_at']);
        });
        Schema::table('applications', function (Blueprint $t) {
            $t->dropConstrainedForeignId('final_session_set_by');
            $t->dropColumn(['final_session', 'final_session_note', 'final_session_set_at']);
        });
    }
};

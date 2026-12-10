<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Higher education only, with three additions:
 * - institutions abroad (country set; null means Nigeria), loaded from the open world universities list;
 * - new or existing (continuing) applicants;
 * - academic results (CGPA) that continuing students give each session to keep their scholarship.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $t) {
            $t->string('country', 80)->nullable()->after('state')->index();
            $t->char('country_code', 2)->nullable()->after('country');
            $t->string('website', 200)->nullable()->after('country_code');
        });

        Schema::table('applications', function (Blueprint $t) {
            $t->string('applicant_type', 10)->default('new')->after('channel')->index();
        });

        Schema::table('admission_records', function (Blueprint $t) {
            $t->string('school_id_number', 40)->nullable()->after('jamb_admission_number');
            $t->string('current_level', 20)->nullable()->after('school_id_number');
        });

        Schema::create('academic_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('institution_id')->nullable()->constrained()->nullOnDelete();
            $t->string('for_session', 9)->index();          // the session the result lets the student be paid for
            $t->string('school_id_number', 40);
            $t->string('current_level', 20)->nullable();
            $t->string('result_session', 20)->nullable();   // the session the result covers, as the student wrote it
            $t->decimal('cgpa', 4, 2);
            $t->decimal('scale', 3, 1);
            $t->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 20)->default('submitted')->index(); // submitted | verified | rejected
            $t->boolean('meets_minimum')->nullable();
            $t->decimal('minimum', 4, 2)->nullable();       // the minimum that applied, on the result's scale
            $t->string('decision', 20)->nullable();         // below the minimum: continue | discontinue
            $t->string('note', 500)->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['student_id', 'for_session']);
        });

        // New students only: JAMB and SSCE papers (JAMB also not for students abroad).
        $now = now();
        foreach (['JAMB_RESULT' => ['applicant' => 'new', 'abroad' => false], 'JAMB_ADMISSION_LETTER' => ['applicant' => 'new', 'abroad' => false],
            'SSCE_RESULT' => ['applicant' => 'new'], 'TESTIMONIAL' => ['applicant' => 'new']] as $code => $cond) {
            DB::table('document_types')->where('code', $code)->whereNull('scholarship_programme_id')->update(['condition' => json_encode($cond), 'updated_at' => $now]);
        }
        DB::table('document_types')->where('code', 'ADMISSION_LETTER')->whereNull('scholarship_programme_id')->update(['condition' => json_encode(['applicant' => 'new']), 'updated_at' => $now]);
        foreach ([
            ['CURRENT_RESULT', 'Current result (statement of result or transcript)', true, 'result', 'Your latest result showing your CGPA, signed or stamped by your institution.', 75],
            ['SCHOOL_ID_CARD', 'School ID card', true, 'admission', 'Front of your current school identity card.', 76],
        ] as [$code, $name, $required, $check, $desc, $order]) {
            if (! DB::table('document_types')->where('code', $code)->whereNull('scholarship_programme_id')->exists()) {
                DB::table('document_types')->insert(['code' => $code, 'name' => $name, 'required' => $required, 'verified_by_check' => $check, 'description' => $desc,
                    'sort_order' => $order, 'condition' => json_encode(['applicant' => 'existing']), 'metadata_schema' => json_encode([]), 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        DB::table('document_types')->whereIn('code', ['CURRENT_RESULT', 'SCHOOL_ID_CARD'])->delete();
        DB::table('document_types')->whereIn('code', ['JAMB_RESULT', 'JAMB_ADMISSION_LETTER', 'SSCE_RESULT', 'TESTIMONIAL', 'ADMISSION_LETTER'])->update(['condition' => null]);
        Schema::dropIfExists('academic_results');
        Schema::table('admission_records', fn (Blueprint $t) => $t->dropColumn(['school_id_number', 'current_level']));
        Schema::table('applications', fn (Blueprint $t) => $t->dropColumn('applicant_type'));
        Schema::table('institutions', fn (Blueprint $t) => $t->dropColumn(['country', 'country_code', 'website']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('source_name')->nullable();
            $table->json('column_map'); // { "system_field": "File Header" }
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('source_name');
            $table->string('original_filename');
            $table->string('file_path');
            $table->json('headers')->nullable();
            $table->json('column_map')->nullable();
            $table->string('status', 20)->default('uploaded'); // uploaded|mapped|staging|validated|committing|committed|rolled_back|failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('warning_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('committed_rows')->default(0);
            $table->text('failure_message')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('commit_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('committed_at')->nullable();
            $table->foreignId('rolled_back_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('source', 20)->default('self_registered'); // legacy_import | self_registered
            $table->foreignId('import_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('record_status', 20)->default('unclaimed')->index(); // unclaimed|claimed|submitted|verified|archived
            $table->string('surname');
            $table->string('first_name');
            $table->string('other_names')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 10)->nullable();
            $table->text('nin')->nullable();          // encrypted
            $table->string('nin_hash', 64)->nullable()->unique(); // keyed hash for lookup
            $table->string('phone', 20)->nullable()->index();
            $table->string('email')->nullable();
            $table->string('state_of_origin')->default('Bauchi');
            $table->foreignId('lga_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ward_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ward_name')->nullable(); // typed when the LGA's ward list is not loaded yet
            $table->string('community')->nullable();
            $table->text('residential_address')->nullable();
            $table->string('school_name')->nullable();
            $table->unsignedSmallInteger('school_graduation_year')->nullable();
            $table->string('legacy_photo_path')->nullable();
            $table->string('passport_photo_path')->nullable();
            $table->json('legacy_extra')->nullable(); // unmapped columns from the source file
            $table->json('locked_fields')->nullable(); // fields that came from import and need a correction request to change
            $table->timestamp('claimed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['surname', 'first_name']);
            $table->index('date_of_birth');
            $table->index(['lga_id', 'date_of_birth']); // duplicate detection: same LGA and DOB
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->json('raw');
            $table->json('normalised')->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending|valid|warning|error|duplicate|committed
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->foreignId('duplicate_of_student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->unsignedInteger('duplicate_of_row')->nullable();
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('excluded')->default(false);
            $table->timestamps();
            $table->index(['import_batch_id', 'status']);
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('relationship', 30);
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->string('occupation')->nullable();
            $table->text('address')->nullable();
            $table->timestamps();
        });

        Schema::create('jamb_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('reg_no', 20)->unique();
            $table->unsignedSmallInteger('exam_year')->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->json('subjects')->nullable(); // [{subject, score}]
            $table->string('first_choice_institution')->nullable();
            $table->string('first_choice_course')->nullable();
            $table->timestamps();
        });

        Schema::create('ssce_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('exam_body', 10); // WAEC | NECO | NABTEB
            $table->unsignedSmallInteger('exam_year')->nullable();
            $table->string('exam_number', 30)->nullable();
            $table->string('exam_type', 10)->default('internal'); // internal | external
            $table->json('subjects')->nullable(); // [{subject, grade}]
            $table->timestamps();
            $table->index(['exam_body', 'exam_number']);
            $table->index('exam_number'); // claim lookup and search by exam number alone
        });

        Schema::create('admission_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->string('faculty')->nullable();
            $table->string('department')->nullable();
            $table->string('admission_session', 20)->nullable();
            $table->string('admission_type', 20)->default('UTME'); // UTME | DE | other
            $table->string('jamb_admission_number', 30)->nullable();
            $table->string('acceptance_status', 20)->default('pending'); // accepted | pending
            $table->boolean('is_scholarship_admission')->default(true);
            $table->timestamps();
        });

        Schema::create('record_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20); // otp | assisted
            $table->foreignId('officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('phone_used', 20)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });

        Schema::create('guardian_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('guardian_name');
            $table->string('relationship', 30);
            $table->string('phone', 20);
            $table->json('scope'); // ["photo","biometrics","data"]
            $table->timestamp('otp_verified_at')->nullable();
            $table->foreignId('consent_document_id')->nullable(); // FK added after documents table
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['guardian_consents', 'record_claims', 'admission_records', 'ssce_records', 'jamb_records', 'guardians',
            'import_rows', 'students', 'import_batches', 'import_mappings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scholarship_programme_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 30)->unique();
            $table->string('status', 30)->default('draft')->index();
            $table->json('completed_steps')->nullable();
            $table->json('declarations')->nullable();
            $table->json('eligibility_result')->nullable();
            $table->decimal('score', 6, 2)->nullable();
            $table->foreignId('assigned_officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['student_id', 'scholarship_programme_id']);
        });

        Schema::create('application_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('reason')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('document_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scholarship_programme_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('required')->default(true);
            $table->json('condition')->nullable();       // e.g. {"under_age": 18}
            $table->json('metadata_schema')->nullable(); // [{key,label,type,required}]
            $table->string('verified_by_check', 30)->nullable(); // which verification check reviews it
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['scholarship_programme_id', 'code']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('document_type_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->string('sha256', 64)->index();
            $table->json('metadata')->nullable();
            $table->string('status', 20)->default('pending'); // pending|verified|rejected|needs_correction
            $table->text('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('guardian_consents', function (Blueprint $table) {
            $table->foreign('consent_document_id')->references('id')->on('documents')->nullOnDelete();
        });

        Schema::create('verification_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30); // identity|indigene|jamb|ssce|admission|biometrics
            $table->string('status', 20)->default('pending'); // pending|verified|rejected|needs_correction
            $table->text('reason')->nullable();
            $table->foreignId('officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['application_id', 'type']);
        });

        Schema::create('correction_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('field', 50);
            $table->text('old_value')->nullable();
            $table->text('new_value');
            $table->text('reason');
            $table->foreignId('evidence_document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('status', 30)->default('pending'); // pending|approved|declined|awaiting_supervisor
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('duplicate_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('other_student_id')->constrained('students')->cascadeOnDelete();
            $table->string('match_type', 30); // jamb|nin|ssce|name_dob_lga|document|face|fingerprint
            $table->decimal('score', 5, 2)->nullable();
            $table->string('status', 20)->default('open'); // open|not_duplicate|merged|disqualified
            $table->text('note')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['student_id', 'other_student_id', 'match_type']);
        });

        Schema::create('appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->text('grounds');
            $table->string('status', 20)->default('open');
            $table->text('decision_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['appeals', 'duplicate_flags', 'correction_requests', 'verification_checks'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('guardian_consents', fn (Blueprint $t) => $t->dropForeign(['consent_document_id']));
        foreach (['documents', 'document_types', 'application_status_history', 'applications'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

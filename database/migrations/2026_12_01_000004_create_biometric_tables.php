<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('context', 20)->default('application'); // application|centre|renewal|disbursement
            $table->string('token', 64)->unique();
            $table->json('challenge'); // ["blink","turn_left"]
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('face_captures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('face_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('context', 20);
            $table->string('image_path');
            $table->json('frame_paths')->nullable();
            $table->json('client_signals')->nullable(); // what the browser detected during the challenge
            $table->boolean('liveness_passed')->nullable();
            $table->decimal('liveness_score', 5, 4)->nullable();
            $table->text('embedding')->nullable(); // encrypted
            $table->decimal('match_passport_score', 5, 4)->nullable();
            $table->decimal('match_legacy_score', 5, 4)->nullable();
            $table->decimal('match_reference_score', 5, 4)->nullable(); // vs online application capture
            $table->string('match_band', 20)->nullable(); // pass|review|flag|unavailable
            $table->boolean('is_current')->default(true);
            $table->foreignId('captured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('device_info')->nullable();
            $table->timestamps();
            $table->index(['student_id', 'context']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('verification_centre_id')->constrained()->cascadeOnDelete();
            $table->date('appointment_date');
            $table->string('slot', 20); // morning | afternoon
            $table->string('status', 20)->default('booked'); // booked|checked_in|completed|no_show|cancelled
            $table->string('qr_token', 64)->unique();
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['verification_centre_id', 'appointment_date']);
        });

        Schema::create('biometric_enrolments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('verification_centre_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 30)->default('not_started');
            // not_started|captured|quality_failed|dedup_pending|enrolled|enrolled_with_exception|duplicate_flagged
            $table->foreignId('officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('dedup_result')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('fingerprint_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biometric_enrolment_id')->constrained()->cascadeOnDelete();
            $table->string('finger', 10); // L_THUMB|R_THUMB|L_INDEX|R_INDEX|...
            $table->text('template'); // encrypted ISO/IEC 19794-2 template (base64 before encryption)
            $table->string('format', 20)->default('ISO_19794_2');
            $table->unsignedTinyInteger('quality')->nullable(); // 0-100 vendor quality or NFIQ mapped
            $table->string('scanner_model')->nullable();
            $table->string('scanner_serial')->nullable();
            $table->timestamps();
            $table->unique(['biometric_enrolment_id', 'finger']);
        });

        Schema::create('biometric_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biometric_enrolment_id')->constrained()->cascadeOnDelete();
            $table->string('finger', 10);
            $table->string('reason'); // amputated|injured|unreadable|other
            $table->text('note')->nullable();
            $table->string('evidence_path')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('biometric_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // finger_1to1 | face_1to1
            $table->string('purpose', 30); // award|renewal|disbursement|spot_check
            $table->decimal('score', 8, 4)->nullable();
            $table->boolean('matched');
            $table->foreignId('officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['biometric_verifications', 'biometric_exceptions', 'fingerprint_templates', 'biometric_enrolments',
            'appointments', 'face_captures', 'face_sessions'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

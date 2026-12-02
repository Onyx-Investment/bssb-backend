<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who a secondary student's money goes to: null = follow the payment round.
        Schema::table('secondary_pupils', function (Blueprint $t) {
            $t->string('pay_to', 20)->nullable()->after('annual_fee'); // school | guardian | student
            $t->json('checks')->nullable()->after('status');           // verification checks, keyed by type
            $t->foreignId('import_batch_id')->nullable()->after('scholarship_programme_id')->constrained()->nullOnDelete();
        });

        // A secondary student's own bank account (the guardian's stays on secondary_pupils).
        Schema::create('secondary_student_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('secondary_pupil_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('bank_code', 20)->nullable();
            $t->string('bank_name', 120)->nullable();
            $t->text('account_number')->nullable(); // encrypted
            $t->string('account_last4', 4)->nullable();
            $t->string('account_number_hash', 64)->nullable()->index();
            $t->string('account_name', 150)->nullable();
            $t->string('resolved_name', 150)->nullable();
            $t->string('name_check', 20)->nullable();
            $t->timestamp('account_checked_at')->nullable();
            $t->timestamps();
        });

        // Screening: live photo and fingerprints taken at a verification centre.
        Schema::create('secondary_screenings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('secondary_pupil_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('verification_centre_id')->nullable()->constrained()->nullOnDelete();
            $t->string('photo_path')->nullable();
            $t->boolean('liveness_passed')->nullable();
            $t->float('liveness_score')->nullable();
            $t->float('photo_match_score')->nullable(); // against the passport photograph, when one was uploaded
            $t->string('photo_band', 12)->nullable();     // pass | review | flag | unavailable
            $t->timestamp('photo_taken_at')->nullable();
            $t->string('status', 30)->default('photo_taken'); // photo_taken | enrolled | enrolled_with_exception | duplicate_flagged
            $t->json('exceptions')->nullable();
            $t->json('dedup_result')->nullable();
            $t->string('duplicate_note', 500)->nullable();
            $t->foreignId('duplicate_cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('officer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('enrolled_at')->nullable();
            $t->timestamps();
        });
        Schema::create('secondary_fingerprints', function (Blueprint $t) {
            $t->id();
            $t->foreignId('secondary_screening_id')->constrained()->cascadeOnDelete();
            $t->string('finger', 10);
            $t->mediumText('template');
            $t->unsignedTinyInteger('quality');
            $t->string('scanner_model', 60)->nullable();
            $t->string('scanner_serial', 60)->nullable();
            $t->timestamps();
        });

        // Payment rounds: default recipient for secondary students. Payments: main award vs allowance.
        Schema::table('payment_rounds', function (Blueprint $t) {
            $t->string('pay_to', 20)->default('school')->after('allowance_amount'); // school | guardian | student | per_student
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->string('purpose', 10)->default('award')->after('payee'); // award | allowance
        });
        DB::table('payments')->where('payee', 'guardian')->whereNotNull('secondary_pupil_id')->update(['purpose' => 'allowance']);
        Schema::table('payments', function (Blueprint $t) {
            $t->unique(['payment_round_id', 'secondary_pupil_id', 'purpose']);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->dropUnique(['payment_round_id', 'secondary_pupil_id', 'payee']);
        });

        // Uploads: the register (tertiary) or secondary school students.
        Schema::table('import_batches', function (Blueprint $t) {
            $t->string('kind', 20)->default('register')->after('id')->index();
        });
        Schema::table('import_rows', function (Blueprint $t) {
            $t->foreignId('secondary_pupil_id')->nullable()->after('student_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('import_rows', fn (Blueprint $t) => $t->dropConstrainedForeignId('secondary_pupil_id'));
        Schema::table('import_batches', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::table('payments', function (Blueprint $t) {
            $t->unique(['payment_round_id', 'secondary_pupil_id', 'payee']);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->dropUnique(['payment_round_id', 'secondary_pupil_id', 'purpose']);
            $t->dropColumn('purpose');
        });
        Schema::table('payment_rounds', fn (Blueprint $t) => $t->dropColumn('pay_to'));
        Schema::dropIfExists('secondary_fingerprints');
        Schema::dropIfExists('secondary_screenings');
        Schema::dropIfExists('secondary_student_accounts');
        Schema::table('secondary_pupils', function (Blueprint $t) {
            $t->dropConstrainedForeignId('import_batch_id');
            $t->dropColumn(['pay_to', 'checks']);
        });
    }
};

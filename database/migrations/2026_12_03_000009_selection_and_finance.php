<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/** Selection criteria, award decisions, bank accounts, payment rounds and bank payment schedules. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scholarship_programmes', function (Blueprint $t) {
            $t->json('selection_rules')->nullable()->after('eligibility_rules');
        });

        Schema::table('applications', function (Blueprint $t) {
            $t->unsignedInteger('selection_rank')->nullable()->after('score');
            $t->string('selection_reason', 120)->nullable()->after('selection_rank');
            $t->foreignId('selected_by')->nullable()->after('selection_reason')->constrained('users')->nullOnDelete();
            $t->timestamp('selected_at')->nullable()->after('selected_by');
            $t->foreignId('awarded_by')->nullable()->after('selected_at')->constrained('users')->nullOnDelete();
            $t->timestamp('awarded_at')->nullable()->after('awarded_by');
        });

        Schema::create('student_bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('bank_code', 10);
            $t->string('bank_name', 100);
            $t->text('account_number'); // encrypted
            $t->string('account_last4', 4);
            $t->string('account_number_hash', 64)->index(); // spots one account used by two students
            $t->string('account_name', 150);
            $t->foreignId('captured_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('payment_rounds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scholarship_programme_id')->constrained()->cascadeOnDelete();
            $t->string('name', 150);
            $t->string('amount_mode', 20); // flat | by_category | per_student
            $t->decimal('flat_amount', 12, 2)->nullable();
            $t->json('category_amounts')->nullable(); // {university, polytechnic, college_of_education}
            $t->string('status', 20)->default('open'); // open | closed
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('payment_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_round_id')->constrained()->cascadeOnDelete();
            $t->string('reference', 40)->unique();
            $t->string('status', 20)->default('prepared'); // prepared | approved | paid | cancelled
            $t->unsignedInteger('count')->default(0);
            $t->decimal('total', 14, 2)->default(0);
            $t->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->string('bank_reference', 120)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_round_id')->constrained()->cascadeOnDelete();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('payment_schedule_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('amount', 12, 2);
            // pending → verified (identity confirmed at the desk) → scheduled → paid | failed; held = stopped by an officer
            $t->string('status', 20)->default('pending');
            $t->string('verification_method', 30)->nullable(); // fingerprint | manual
            $t->string('verification_note', 500)->nullable();
            $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('verified_at')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['payment_round_id', 'student_id']);
            $t->index(['payment_round_id', 'status']);
        });

        Role::findOrCreate('finance_officer', 'web');
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_schedules');
        Schema::dropIfExists('payment_rounds');
        Schema::dropIfExists('student_bank_accounts');
        Schema::table('applications', function (Blueprint $t) {
            $t->dropConstrainedForeignId('selected_by');
            $t->dropConstrainedForeignId('awarded_by');
            $t->dropColumn(['selection_rank', 'selection_reason', 'selected_at', 'awarded_at']);
        });
        Schema::table('scholarship_programmes', fn (Blueprint $t) => $t->dropColumn('selection_rules'));
    }
};

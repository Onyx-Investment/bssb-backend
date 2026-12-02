<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Paystack name check on student accounts.
        Schema::table('student_bank_accounts', function (Blueprint $t) {
            $t->string('resolved_name', 150)->nullable()->after('account_name');
            $t->string('name_check', 20)->default('unconfirmed')->after('resolved_name'); // matched | partial | mismatch | unconfirmed
            $t->timestamp('checked_at')->nullable()->after('name_check');
        });

        // Two schemes: tertiary (university etc.) and secondary (indigent pupils). Each programme has a budget.
        Schema::table('scholarship_programmes', function (Blueprint $t) {
            $t->string('level', 20)->default('tertiary')->after('code')->index();
            $t->decimal('budget', 16, 2)->nullable()->after('session');
        });

        $bank = function (Blueprint $t) {
            $t->string('bank_code', 20)->nullable();
            $t->string('bank_name', 120)->nullable();
            $t->text('account_number')->nullable(); // encrypted
            $t->string('account_last4', 4)->nullable();
            $t->string('account_number_hash', 64)->nullable()->index();
            $t->string('account_name', 150)->nullable();
            $t->string('resolved_name', 150)->nullable();
            $t->string('name_check', 20)->nullable();
            $t->timestamp('account_checked_at')->nullable();
        };

        Schema::create('secondary_schools', function (Blueprint $t) use ($bank) {
            $t->id();
            $t->string('name', 200);
            $t->foreignId('lga_id')->nullable()->constrained()->nullOnDelete();
            $t->string('address', 300)->nullable();
            $t->string('ownership', 20)->default('public'); // public | private | community
            $t->string('principal_name', 150)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('email', 150)->nullable();
            $bank($t);
            $t->boolean('active')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['name', 'lga_id']);
        });

        Schema::create('secondary_pupils', function (Blueprint $t) use ($bank) {
            $t->id();
            $t->string('reference', 40)->unique();
            $t->foreignId('scholarship_programme_id')->constrained()->cascadeOnDelete();
            $t->foreignId('secondary_school_id')->constrained()->restrictOnDelete();
            $t->string('class_level', 5); // JSS1 … SS3
            $t->string('admission_number', 40)->nullable();
            $t->string('surname', 80);
            $t->string('first_name', 80);
            $t->string('other_names', 120)->nullable();
            $t->string('gender', 10);
            $t->date('date_of_birth')->nullable();
            $t->foreignId('lga_id')->constrained();
            $t->string('ward_name', 120)->nullable();
            $t->string('community', 120)->nullable();
            $t->string('address', 300)->nullable();
            $t->string('photo_path')->nullable();
            // Parent or guardian, and the household's circumstances.
            $t->string('guardian_name', 150);
            $t->string('guardian_relationship', 30);
            $t->string('guardian_phone', 20)->nullable();
            $t->string('guardian_occupation', 120)->nullable();
            $t->unsignedSmallInteger('household_size')->nullable();
            $t->string('household_income', 20)->nullable(); // none | below_30k | 30k_70k | above_70k (monthly, ₦)
            $t->json('indigence_reasons')->nullable();
            $t->text('indigence_note')->nullable();
            $t->decimal('annual_fee', 12, 2)->nullable(); // the school's fees for this pupil, per session
            $bank($t); // guardian's account, for the allowance
            $t->string('status', 20)->default('nominated'); // nominated | approved | rejected | withdrawn
            $t->string('decision_note', 500)->nullable();
            $t->foreignId('nominated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('approved_at')->nullable();
            $t->timestamps();
            $t->index(['scholarship_programme_id', 'status']);
            $t->index(['surname', 'first_name']);
        });

        Schema::create('secondary_pupil_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('secondary_pupil_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 30); // indigence_letter | school_letter | passport | other
            $t->string('path');
            $t->string('original_name', 200);
            $t->string('mime', 100);
            $t->unsignedInteger('size');
            $t->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        // Payments can now go to a student, a school (fees for one pupil) or a pupil's guardian (allowance).
        Schema::table('payments', function (Blueprint $t) {
            $t->string('payee', 10)->default('student')->after('payment_round_id');
            $t->foreignId('secondary_pupil_id')->nullable()->after('application_id')->constrained()->cascadeOnDelete();
            $t->foreignId('secondary_school_id')->nullable()->after('secondary_pupil_id')->constrained()->restrictOnDelete();
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->dropForeign(['student_id']);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->foreignId('student_id')->nullable()->change();
            $t->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $t->unique(['payment_round_id', 'secondary_pupil_id', 'payee']);
        });
        Schema::table('payment_rounds', function (Blueprint $t) {
            $t->decimal('allowance_amount', 12, 2)->nullable()->after('category_amounts'); // secondary: per pupil, paid to the guardian
        });

    }

    public function down(): void
    {
        Schema::table('payment_rounds', fn (Blueprint $t) => $t->dropColumn('allowance_amount'));
        Schema::table('payments', function (Blueprint $t) {
            $t->dropUnique(['payment_round_id', 'secondary_pupil_id', 'payee']);
            $t->dropConstrainedForeignId('secondary_school_id');
            $t->dropConstrainedForeignId('secondary_pupil_id');
            $t->dropColumn('payee');
        });
        Schema::dropIfExists('secondary_pupil_documents');
        Schema::dropIfExists('secondary_pupils');
        Schema::dropIfExists('secondary_schools');
        Schema::table('scholarship_programmes', fn (Blueprint $t) => $t->dropColumn(['level', 'budget']));
        Schema::table('student_bank_accounts', fn (Blueprint $t) => $t->dropColumn(['resolved_name', 'name_check', 'checked_at']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paying approved bank schedules straight into beneficiaries' accounts through Paystack Transfers.
 * Each payment keeps a fixed reference per attempt, so Paystack never pays the same attempt twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->string('transfer_reference', 60)->nullable()->unique()->after('paid_at');
            $t->string('transfer_code', 60)->nullable()->after('transfer_reference');
            $t->string('transfer_status', 20)->nullable()->after('transfer_code'); // queued | pending | success | failed | reversed | unknown
            $t->string('transfer_message', 500)->nullable()->after('transfer_status');
            $t->unsignedTinyInteger('transfer_attempts')->default(0)->after('transfer_message');
        });
        Schema::table('payment_schedules', function (Blueprint $t) {
            $t->string('method', 12)->default('bank_file')->after('status'); // bank_file | paystack
            $t->foreignId('transfer_started_by')->nullable()->after('method')->constrained('users')->nullOnDelete();
            $t->timestamp('transfer_started_at')->nullable()->after('transfer_started_by');
        });
        // Paystack transfer recipients, one per bank account (looked up by a hash, never by the plain number).
        Schema::create('paystack_recipients', function (Blueprint $t) {
            $t->id();
            $t->string('account_key', 64)->unique(); // sha256 of bank code and account number
            $t->string('recipient_code', 60);
            $t->string('account_name', 150)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paystack_recipients');
        Schema::table('payment_schedules', function (Blueprint $t) {
            $t->dropConstrainedForeignId('transfer_started_by');
            $t->dropColumn(['method', 'transfer_started_at']);
        });
        Schema::table('payments', function (Blueprint $t) {
            $t->dropUnique(['transfer_reference']);
            $t->dropColumn(['transfer_reference', 'transfer_code', 'transfer_status', 'transfer_message', 'transfer_attempts']);
        });
    }
};

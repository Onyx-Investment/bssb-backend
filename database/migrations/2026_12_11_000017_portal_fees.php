<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Portal access fee: when switched on, a student pays once per session through Paystack before using the portal. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_fees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('scholarship_programme_id')->constrained()->cascadeOnDelete();
            $t->decimal('amount', 12, 2);
            $t->string('reference', 60)->unique();
            $t->string('status', 12)->default('pending'); // pending | paid | failed | waived
            $t->string('channel', 30)->nullable(); // card | bank | ussd | bank_transfer … (from Paystack)
            $t->string('gateway_response', 255)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->foreignId('waived_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('waiver_reason', 500)->nullable();
            $t->timestamps();
            $t->index(['student_id', 'scholarship_programme_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_fees');
    }
};

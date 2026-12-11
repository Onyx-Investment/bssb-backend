<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stopping payments needs two people: one officer asks (with a reason), a different supervisor approves.
 * Until it is approved nothing changes for the student.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['students', 'secondary_pupils'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('payment_stop_requested_at')->nullable();
                $t->string('payment_stop_request_reason', 500)->nullable();
                $t->foreignId('payment_stop_requested_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('payment_stop_approved_by')->nullable()->constrained('users')->nullOnDelete();
                $t->index('payment_stop_requested_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['students', 'secondary_pupils'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['payment_stop_requested_at']);
                $t->dropConstrainedForeignId('payment_stop_requested_by');
                $t->dropConstrainedForeignId('payment_stop_approved_by');
                $t->dropColumn(['payment_stop_requested_at', 'payment_stop_request_reason']);
            });
        }
    }
};

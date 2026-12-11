<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An officer can stop a student's payments (for example: withdrew, suspended, deceased, found ineligible).
 * The stop is on the student, so it holds in every later round and session until someone resumes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['students', 'secondary_pupils'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('payment_stopped_at')->nullable();
                $t->string('payment_stop_reason', 500)->nullable();
                $t->foreignId('payment_stopped_by')->nullable()->constrained('users')->nullOnDelete();
                $t->index('payment_stopped_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['students', 'secondary_pupils'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['payment_stopped_at']);
                $t->dropConstrainedForeignId('payment_stopped_by');
                $t->dropColumn(['payment_stopped_at', 'payment_stop_reason']);
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Once a student has booked screening, they cannot rebook themselves: they ask for a change of centre or a
 * change of date/time (one or the other), and an officer approves or rejects it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointment_change_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('student_id')->constrained()->cascadeOnDelete();
            $t->foreignId('appointment_id')->constrained()->cascadeOnDelete();
            $t->string('type', 10); // centre | date
            $t->foreignId('from_centre_id')->constrained('verification_centres');
            $t->date('from_date');
            $t->string('from_slot', 20);
            $t->foreignId('verification_centre_id')->constrained(); // requested centre (same centre for a date change)
            $t->date('appointment_date');
            $t->string('slot', 20);
            $t->string('reason', 500);
            $t->string('status', 12)->default('pending'); // pending | approved | rejected | cancelled
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_change_requests');
    }
};

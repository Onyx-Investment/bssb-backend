<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The screening exercise calendar: the days a centre is open and the times students can book on each day.
 * A row with no centre applies to every centre; a centre's own row for the same date replaces it for that
 * centre (an empty list of times closes that centre for the day).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('screening_days', function (Blueprint $t) {
            $t->id();
            $t->foreignId('verification_centre_id')->nullable()->constrained()->cascadeOnDelete();
            $t->date('date');
            $t->json('times'); // [{start: "09:00", end: "10:00", capacity: 20}]
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['verification_centre_id', 'date']);
            $t->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screening_days');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Applications filled by an officer at a verification centre on the student's behalf. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('channel', 20)->default('online')->after('status'); // online | assisted
            $table->foreignId('assisted_by')->nullable()->after('channel')->constrained('users')->nullOnDelete();
            $table->index('channel');
        });
        Schema::table('guardian_consents', function (Blueprint $table) {
            // Set when the guardian was present and an officer recorded consent instead of an SMS code.
            $table->foreignId('attested_by')->nullable()->after('otp_verified_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guardian_consents', fn (Blueprint $t) => $t->dropConstrainedForeignId('attested_by'));
        Schema::table('applications', function (Blueprint $t) {
            $t->dropIndex(['channel']);
            $t->dropConstrainedForeignId('assisted_by');
            $t->dropColumn('channel');
        });
    }
};

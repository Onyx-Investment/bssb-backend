<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Students already in school are not all scholars: some apply for the first time. A student already in school
 * can say they are already on the scholarship; an officer confirms or rejects it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $t) {
            $t->string('scholar_claim', 12)->nullable()->after('applicant_type'); // declared | confirmed | rejected
            $t->foreignId('scholar_claim_by')->nullable()->after('scholar_claim')->constrained('users')->nullOnDelete();
            $t->timestamp('scholar_claim_at')->nullable()->after('scholar_claim_by');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $t) {
            $t->dropConstrainedForeignId('scholar_claim_by');
            $t->dropColumn(['scholar_claim', 'scholar_claim_at']);
        });
    }
};

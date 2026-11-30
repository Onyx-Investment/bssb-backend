<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('senatorial_districts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('lgas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('senatorial_district_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name')->unique();
            $table->string('code', 10)->unique();
            $table->timestamps();
        });

        Schema::create('lga_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lga_id')->constrained()->cascadeOnDelete();
            $table->string('alias')->unique(); // stored normalised: upper-case, no punctuation
            $table->timestamps();
        });

        Schema::create('wards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lga_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['lga_id', 'name']);
        });

        Schema::create('institutions', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('acronym', 20)->nullable();
            $table->string('type', 20); // federal | state | private
            $table->string('category', 30)->default('university'); // university | polytechnic | college_of_education
            $table->string('state')->nullable();
            $table->boolean('approved')->default(true);
            $table->timestamps();
        });

        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('faculty')->nullable();
            $table->string('department')->nullable();
            $table->string('name');
            $table->unsignedTinyInteger('duration_years')->default(4);
            $table->boolean('approved')->default(true);
            $table->timestamps();
            $table->unique(['institution_id', 'name']);
        });

        Schema::create('scholarship_programmes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 30)->unique();
            $table->unsignedSmallInteger('year');
            $table->string('session', 20); // e.g. 2026/2027
            $table->timestamp('opens_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->json('eligibility_rules')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('verification_centres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lga_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('address')->nullable();
            $table->unsignedSmallInteger('daily_capacity')->default(100);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('lga_signatories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lga_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('title')->default('Executive Chairman');
            $table->date('tenure_start');
            $table->date('tenure_end')->nullable();
            $table->string('specimen_signature_path')->nullable();
            $table->string('stamp_path')->nullable();
            $table->timestamps();
            $table->index(['lga_id', 'tenure_start']);
        });

        Schema::create('staff_scopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lga_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('verification_centre_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('otp_codes', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->index();
            $table->string('purpose', 30);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reference_counters', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->unsignedBigInteger('value')->default(0);
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['system_settings', 'reference_counters', 'otp_codes', 'staff_scopes', 'lga_signatories', 'verification_centres',
            'scholarship_programmes', 'courses', 'institutions', 'wards', 'lga_aliases', 'lgas', 'senatorial_districts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

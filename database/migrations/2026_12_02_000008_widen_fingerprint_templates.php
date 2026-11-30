<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DigitalPersona readers send a PNG fingerprint image ("png:<base64>"), larger than an ISO template once encrypted. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fingerprint_templates', fn (Blueprint $t) => $t->mediumText('template')->change());
    }

    public function down(): void
    {
        Schema::table('fingerprint_templates', fn (Blueprint $t) => $t->text('template')->change());
    }
};

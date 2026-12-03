<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ask the person registering for a selfie (off by default; set per event form and per form template).
        Schema::table('registration_forms', fn (Blueprint $t) => $t->boolean('selfie_required')->default(false)->after('email_required'));
        Schema::table('form_templates', fn (Blueprint $t) => $t->boolean('selfie_required')->default(false)->after('email_required'));
        // Path of the encrypted photo on the private disk (see App\Support\Selfie).
        Schema::table('attendees', fn (Blueprint $t) => $t->string('selfie_path')->nullable());
    }

    public function down(): void
    {
        Schema::table('registration_forms', fn (Blueprint $t) => $t->dropColumn('selfie_required'));
        Schema::table('form_templates', fn (Blueprint $t) => $t->dropColumn('selfie_required'));
        Schema::table('attendees', fn (Blueprint $t) => $t->dropColumn('selfie_path'));
    }
};

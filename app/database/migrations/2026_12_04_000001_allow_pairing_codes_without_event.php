<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phones can be enrolled before any event exists (e.g. an empty on-site server) and assigned later. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_enrollment_tokens', function (Blueprint $table) {
            $table->char('event_id', 26)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Codes without an event can't be kept when going back.
        DB::table('device_enrollment_tokens')->whereNull('event_id')->delete();
        Schema::table('device_enrollment_tokens', function (Blueprint $table) {
            $table->char('event_id', 26)->nullable(false)->change();
        });
    }
};

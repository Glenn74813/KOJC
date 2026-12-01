<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendees choose their zone when registering online. Each event decides per zone whether it is open for
 * online registration (on by default); the zone chosen is kept on the registration (for approval / waitlist).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_groups', function (Blueprint $table) {
            $table->boolean('allow_online')->default(true)->after('allow_walkin');
        });
        Schema::table('registrations', function (Blueprint $table) {
            $table->foreignUlid('seat_group_id')->nullable()->after('form_id')->constrained('seat_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('registrations', fn (Blueprint $table) => $table->dropConstrainedForeignId('seat_group_id'));
        Schema::table('seat_groups', fn (Blueprint $table) => $table->dropColumn('allow_online'));
    }
};

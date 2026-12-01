<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_zones', function (Blueprint $table) {
            // Physical seats in the zone. Sum over a venue's zones <= venues.approved_capacity;
            // seat groups placed in the zone (per event) may not exceed it.
            $table->unsignedInteger('capacity')->default(0)->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('venue_zones', fn (Blueprint $table) => $table->dropColumn('capacity'));
    }
};

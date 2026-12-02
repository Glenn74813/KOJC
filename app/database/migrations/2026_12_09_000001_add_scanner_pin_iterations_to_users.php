<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PBKDF2 rounds per supervisor PIN: null = 100,000 (PINs set before 2026-12-09); new PINs use more. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('scanner_pin_iterations')->nullable()->after('scanner_pin_salt');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('scanner_pin_iterations');
        });
    }
};

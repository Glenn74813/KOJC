<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Until when a phone whose key has expired may get a new one with its old key + signing key ("Renew key").
        Schema::table('scanner_devices', fn (Blueprint $t) => $t->timestamp('renewal_allowed_until')->nullable()->after('rotation_requested_at'));
    }

    public function down(): void
    {
        Schema::table('scanner_devices', fn (Blueprint $t) => $t->dropColumn('renewal_allowed_until'));
    }
};

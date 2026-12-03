<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who the ticket is sent to, when not the ticket's own holder (a group member asking for the group's QR).
        Schema::table('credential_deliveries', fn (Blueprint $t) => $t->string('recipient_attendee_id', 26)->nullable()->after('ticket_id'));
    }

    public function down(): void
    {
        Schema::table('credential_deliveries', fn (Blueprint $t) => $t->dropColumn('recipient_attendee_id'));
    }
};

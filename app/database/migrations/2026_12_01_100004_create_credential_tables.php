<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Public keys only. Private keys live in files outside the database.
        Schema::create('signing_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedTinyInteger('kid')->unique(); // 1 byte, embedded in QR payloads
            $table->string('purpose', 20);                  // ticket | walkin | bundle
            $table->string('algorithm', 20)->default('ed25519');
            $table->string('public_key', 64);               // base64
            $table->string('status', 20)->default('active'); // active | retired
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->syncable();
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('attendee_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('ticket_type_id')->constrained();
            $table->foreignUlid('seat_group_id')->constrained();
            $table->foreignUlid('assigned_gate_id')->nullable()->constrained('event_gates')->nullOnDelete();
            $table->string('seat_id', 26)->nullable(); // later phase: individual seats
            $table->string('short_code', 12)->unique();   // Code 128 / manual entry
            $table->string('status', 20)->default('active')->index(); // active | cancelled | refunded | voided | transferred | revoked
            $table->unsignedSmallInteger('credential_version')->default(1);
            $table->boolean('is_walkin')->default(false);
            $table->text('qr_payload')->nullable(); // signed payload, stored so any server can reprint it
            $table->unsignedTinyInteger('signing_kid')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 500)->nullable();
            $table->syncable();
            $table->index(['event_id', 'id']);
            $table->index(['event_id', 'seat_group_id', 'status']);
        });

        // Append-only delta feed that scanners pull ("changes since seq N").
        Schema::create('ticket_status_changes', function (Blueprint $table) {
            $table->id('seq');                  // server-local order
            $table->ulid('id')->unique();       // global identity for sync
            $table->string('event_id', 26)->index();
            $table->string('ticket_id', 26)->index();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->unsignedSmallInteger('credential_version')->default(1);
            $table->string('changed_by', 26)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('origin', 60);
            $table->timestamp('changed_at');
            $table->timestamp('synced_at')->nullable();
            $table->index(['event_id', 'seq']);
        });

        Schema::create('credential_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 10); // sms | email | print
            $table->string('destination_masked', 120)->nullable();
            $table->string('status', 20)->default('queued'); // queued | sent | failed
            $table->string('provider', 40)->nullable();
            $table->string('provider_message_id', 120)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->syncable();
        });
    }

    public function down(): void
    {
        foreach (['credential_deliveries', 'ticket_status_changes', 'tickets', 'signing_keys'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

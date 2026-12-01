<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scanner_devices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('device_uuid', 64)->unique(); // generated on the phone
            $table->string('device_type', 20)->default('scanner'); // scanner | kiosk
            $table->string('name');
            $table->string('platform', 120)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('status', 20)->default('active'); // pending | active | suspended | revoked | lost
            $table->text('public_key')->nullable(); // WebCrypto P-256 SPKI (base64) for request signatures
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->unsignedTinyInteger('battery_level')->nullable();
            $table->boolean('battery_charging')->nullable();
            $table->unsignedInteger('pending_queue_count')->default(0);
            $table->unsignedInteger('config_version')->nullable();
            $table->unsignedBigInteger('ticket_delta_seq')->nullable();
            $table->unsignedInteger('local_ticket_count')->nullable();
            $table->timestamp('force_sync_requested_at')->nullable();
            $table->timestamp('rotation_requested_at')->nullable();
            $table->syncable();
        });

        Schema::create('scanner_device_assignments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('scanner_devices')->cascadeOnDelete();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('gate_id')->nullable()->constrained('event_gates')->nullOnDelete();
            $table->foreignUlid('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('effective_from');
            $table->dateTime('effective_until')->nullable();
            $table->string('status', 20)->default('active'); // active | ended
            $table->string('assigned_by', 26)->nullable();
            $table->syncable();
            $table->index(['device_id', 'status']);
            $table->index(['gate_id', 'status']);
        });

        Schema::create('device_enrollment_tokens', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('gate_id')->nullable()->constrained('event_gates')->nullOnDelete();
            $table->foreignUlid('intended_staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('device_type', 20)->default('scanner');
            $table->string('lookup', 8)->unique(); // public part of the pairing code
            $table->string('token_hash', 64);      // SHA-256 of the secret part; plaintext is never stored
            $table->string('label')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->string('used_by_device_id', 26)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->string('created_by', 26)->nullable();
            $table->syncable();
        });

        Schema::create('device_credentials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('scanner_devices')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->json('scopes');
            $table->string('event_id', 26)->nullable();
            $table->string('gate_id', 26)->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoke_reason', 255)->nullable();
            $table->string('rotated_from_id', 26)->nullable();
            $table->syncable();
        });

        Schema::create('device_status_history', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('device_id')->constrained('scanner_devices')->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('actor_id', 26)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('origin', 60);
            $table->timestamp('created_at');
            $table->timestamp('synced_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['device_status_history', 'device_credentials', 'device_enrollment_tokens', 'scanner_device_assignments', 'scanner_devices'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

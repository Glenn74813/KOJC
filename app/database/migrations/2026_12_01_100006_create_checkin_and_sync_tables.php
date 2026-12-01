<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every scan attempt. Append-only. The ULID is generated on the device and
        // doubles as the idempotency key for uploads.
        Schema::create('checkin_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('event_id', 26);
            $table->string('ticket_id', 26)->nullable();
            $table->string('raw_code_hash', 64)->nullable();
            $table->string('input_method', 20); // camera_qr | camera_code128 | hid | manual_lookup
            $table->string('direction', 4)->default('in'); // in | out
            $table->string('result_code', 30);
            $table->boolean('admitted')->default(false);
            $table->string('seat_group_id', 26)->nullable();
            $table->string('assigned_gate_id', 26)->nullable();
            $table->string('scanned_gate_id', 26)->nullable();
            $table->string('device_id', 26);
            $table->string('operator_user_id', 26)->nullable();
            $table->string('override_by', 26)->nullable();
            $table->string('override_reason', 500)->nullable();
            $table->string('overrides_checkin_id', 26)->nullable();
            $table->timestamp('device_scanned_at', 3);
            $table->timestamp('received_at', 3)->nullable();
            $table->timestamp('synced_to_cloud_at')->nullable();
            $table->unsignedInteger('config_version')->nullable();
            $table->string('origin', 60);
            $table->index(['event_id', 'scanned_gate_id', 'device_scanned_at']);
            $table->index(['event_id', 'result_code', 'device_scanned_at']);
            $table->index(['ticket_id', 'device_scanned_at']);
            $table->index(['event_id', 'received_at']);
        });

        // Projection of who is inside. Rebuildable from checkin_events.
        Schema::create('ticket_admissions', function (Blueprint $table) {
            $table->string('ticket_id', 26)->primary();
            $table->string('event_id', 26);
            $table->string('state', 10); // inside | outside
            $table->timestamp('first_admitted_at', 3)->nullable();
            $table->timestamp('last_event_at', 3)->nullable();
            $table->string('last_checkin_id', 26)->nullable();
            $table->string('last_device_id', 26)->nullable();
            $table->unsignedInteger('admit_count')->default(0);
            $table->timestamp('updated_at', 3)->nullable();
            $table->index(['event_id', 'updated_at']);
            $table->index(['event_id', 'state']);
        });

        Schema::create('admission_conflicts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('event_id', 26)->index();
            $table->string('ticket_id', 26)->index();
            $table->string('type', 40); // multi_device_admission | admitted_after_revocation
            $table->json('checkin_ids');
            $table->json('device_ids');
            $table->string('status', 20)->default('open'); // open | reviewed | dismissed
            $table->string('reviewed_by', 26)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('notes')->nullable();
            $table->syncable();
        });

        Schema::create('sync_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('event_id', 26)->nullable();
            $table->string('direction', 20); // cloud_to_onsite | onsite_to_cloud
            $table->string('mode', 20);      // bundle_file | api
            $table->string('status', 20)->default('running');
            $table->json('counts')->nullable();
            $table->string('checksum', 64)->nullable();
            $table->text('error')->nullable();
            $table->string('initiated_by', 26)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->syncable();
        });

        Schema::create('sync_cursors', function (Blueprint $table) {
            $table->id();
            $table->string('peer', 60);
            $table->string('event_id', 26);
            $table->string('direction', 20);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['peer', 'event_id', 'direction']);
        });
    }

    public function down(): void
    {
        foreach (['sync_cursors', 'sync_runs', 'admission_conflicts', 'ticket_admissions', 'checkin_events'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

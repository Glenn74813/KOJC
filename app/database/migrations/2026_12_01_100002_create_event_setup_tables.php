<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venues', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->string('address')->nullable();
            $table->unsignedInteger('approved_capacity');
            $table->syncable();
        });

        Schema::create('venue_zones', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('venue_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->text('description')->nullable();
            $table->syncable();
            $table->unique(['venue_id', 'code']);
        });

        Schema::create('events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('venue_id')->constrained();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 30)->default('draft')->index();
            $table->unsignedInteger('approved_capacity');
            $table->dateTime('registration_opens_at')->nullable();
            $table->dateTime('registration_closes_at')->nullable();
            $table->string('reentry_policy', 30)->default('none'); // none | exit_scan_required | unlimited
            $table->unsignedInteger('duplicate_window_seconds')->default(10);
            $table->unsignedSmallInteger('device_lease_hours')->default(12);
            $table->boolean('capacity_override')->default(false);
            $table->string('capacity_override_reason', 500)->nullable();
            $table->unsignedInteger('config_version')->default(1);
            $table->syncable();
        });

        Schema::create('event_sessions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->syncable();
        });

        Schema::create('event_gates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gate_code', 30);
            $table->string('name');
            $table->string('location_description')->nullable();
            $table->string('gate_type', 30)->default('entry'); // entry | exit | entry_exit | internal_checkpoint
            $table->string('status', 20)->default('active');  // active | inactive
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['event_id', 'gate_code']);
        });

        Schema::create('seat_groups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->string('color', 20)->nullable();
            $table->unsignedInteger('capacity');
            // Active tickets allocated. Changed only by atomic conditional UPDATEs.
            $table->unsignedInteger('allocated_count')->default(0);
            $table->boolean('allow_walkin')->default(false);
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['event_id', 'code']);
        });

        Schema::create('seat_group_gate_access', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // No CASCADE here: MySQL forbids it on a column used by a stored generated column.
            $table->foreignUlid('seat_group_id')->constrained();
            $table->foreignUlid('gate_id')->constrained('event_gates')->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->dateTime('effective_from')->nullable();
            $table->dateTime('effective_until')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('authorized_by', 26)->nullable();
            $table->string('created_by', 26)->nullable();
            // At most one open-ended primary gate per seat group.
            $table->string('primary_guard', 26)->nullable()
                ->storedAs('IF(is_primary = 1 AND effective_until IS NULL, seat_group_id, NULL)');
            $table->syncable();
            $table->unique('primary_guard');
            $table->index(['seat_group_id', 'gate_id']);
        });

        Schema::create('ticket_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('default_seat_group_id')->nullable()->constrained('seat_groups')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->boolean('is_walkin')->default(false);
            $table->boolean('reentry_allowed')->nullable(); // null = inherit event policy
            $table->dateTime('valid_from')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->unsignedSmallInteger('max_per_registration')->default(50);
            $table->unsignedInteger('price_centavos')->nullable(); // later phase: payments
            $table->syncable();
            $table->unique(['event_id', 'code']);
        });
    }

    public function down(): void
    {
        foreach (['ticket_types', 'seat_group_gate_access', 'seat_groups', 'event_gates', 'event_sessions', 'events', 'venue_zones', 'venues'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Configuration module:
 *  - Gates belong to the venue (venue_gates). Each event gets a copy in event_gates
 *    (linked by venue_gate_id) that it can only switch on/off.
 *  - Seating plans: reusable seat groups + gate mapping + ticket types per venue,
 *    copied into an event when chosen.
 *  - Registration form templates: reusable fields + privacy notice, copied into an event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venue_gates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('venue_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_zone_id')->constrained('venue_zones');
            $table->string('gate_code', 30);
            $table->string('name');
            $table->string('location_description')->nullable();
            $table->string('gate_type', 30)->default('entry');
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['venue_id', 'gate_code']);
        });

        Schema::table('event_gates', function (Blueprint $table) {
            $table->foreignUlid('venue_gate_id')->nullable()->after('event_id')->constrained('venue_gates')->nullOnDelete();
        });

        Schema::create('seating_plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('venue_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->syncable();
        });

        Schema::create('seating_plan_groups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('seating_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_zone_id')->constrained('venue_zones');
            $table->string('code', 30);
            $table->string('name');
            $table->string('color', 20)->nullable();
            $table->unsignedInteger('capacity');
            $table->boolean('allow_walkin')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['seating_plan_id', 'code']);
        });

        Schema::create('seating_plan_group_gates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('seating_plan_group_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('venue_gate_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->syncable();
            $table->unique(['seating_plan_group_id', 'venue_gate_id'], 'plan_group_gate_unique');
        });

        Schema::create('seating_plan_ticket_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('seating_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('default_group_id')->nullable()->constrained('seating_plan_groups')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name');
            $table->boolean('is_walkin')->default(false);
            $table->boolean('reentry_allowed')->nullable();
            $table->unsignedSmallInteger('max_per_registration')->default(10);
            $table->syncable();
            $table->unique(['seating_plan_id', 'code']);
        });

        Schema::create('form_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->boolean('requires_approval')->default(false);
            $table->boolean('waitlist_enabled')->default(true);
            $table->boolean('email_required')->default(false);
            $table->unsignedSmallInteger('max_group_size')->default(1);
            $table->text('consent_text');
            $table->string('consent_version', 20)->default('1');
            $table->syncable();
        });

        Schema::create('form_template_fields', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('form_template_id')->constrained()->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('label');
            $table->string('type', 20)->default('text');
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_sensitive')->default(false);
            $table->string('applies_to', 20)->default('each_attendee');
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['form_template_id', 'key']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->foreignUlid('seating_plan_id')->nullable()->after('venue_id')->constrained()->nullOnDelete();
            $table->foreignUlid('form_template_id')->nullable()->after('seating_plan_id')->constrained()->nullOnDelete();
        });

        // Existing event gates become venue gates (one per venue + gate code).
        $now = now();
        foreach (DB::table('event_gates as g')->join('events as e', 'e.id', '=', 'g.event_id')
            ->orderBy('g.created_at')->get(['g.*', 'e.venue_id']) as $g) {
            $zone = $g->venue_zone_id ?: DB::table('venue_zones')->where('venue_id', $g->venue_id)->orderBy('code')->value('id');
            if (! $zone) {
                continue; // a venue without zones: left for the admin to fix
            }
            $vg = DB::table('venue_gates')->where('venue_id', $g->venue_id)->where('gate_code', $g->gate_code)->value('id');
            if (! $vg) {
                $vg = strtolower((string) Str::ulid());
                DB::table('venue_gates')->insert([
                    'id' => $vg, 'venue_id' => $g->venue_id, 'venue_zone_id' => $zone, 'gate_code' => $g->gate_code, 'name' => $g->name,
                    'location_description' => $g->location_description, 'gate_type' => $g->gate_type, 'status' => 'active',
                    'sort_order' => $g->sort_order, 'origin' => config('ems.origin', 'cloud'), 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('event_gates')->where('id', $g->id)->update(['venue_gate_id' => $vg, 'venue_zone_id' => $zone]);
        }
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('form_template_id');
            $table->dropConstrainedForeignId('seating_plan_id');
        });
        Schema::table('event_gates', fn (Blueprint $table) => $table->dropConstrainedForeignId('venue_gate_id'));
        foreach (['form_template_fields', 'form_templates', 'seating_plan_ticket_types', 'seating_plan_group_gates', 'seating_plan_groups', 'seating_plans', 'venue_gates'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

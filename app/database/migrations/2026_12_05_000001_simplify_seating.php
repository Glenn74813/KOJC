<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One seating model (docs/plans/seating-simplification.md): a venue zone is a seating section with its seats
 * (numbered seat records, or free seating) and its gates. Each event has exactly one seat group per zone,
 * maintained by App\Actions\Setup\EventSeating. Seating plans are removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('venue_zones', function (Blueprint $table) {
            $table->string('seat_numbering', 10)->default('free')->after('capacity'); // numbered | free
        });

        Schema::create('venue_seats', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('venue_zone_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('label', 40);
            $table->string('status', 12)->default('available'); // available | blocked
            $table->string('block_reason', 255)->nullable();
            $table->syncable();
            $table->unique(['venue_zone_id', 'number']);
            $table->index(['venue_zone_id', 'status', 'number']);
        });

        Schema::table('seat_groups', function (Blueprint $table) {
            $table->boolean('follows_zone')->default(true)->after('capacity'); // seats = the zone's seats
            $table->boolean('numbered')->default(false)->after('follows_zone');
            $table->unsignedInteger('seat_cursor')->default(0)->after('allocated_count'); // last seat number given out
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignUlid('venue_seat_id')->nullable()->after('seat_group_id')->constrained('venue_seats')->nullOnDelete();
            $table->string('seat_label', 40)->nullable()->after('venue_seat_id');
            // A seat is held by at most one active ticket per event (released seats are set to NULL).
            $table->unique(['event_id', 'venue_seat_id']);
        });

        Schema::table('registration_forms', function (Blueprint $table) {
            $table->foreignUlid('seat_group_id')->nullable()->after('ticket_type_id')->constrained('seat_groups')->nullOnDelete();
        });

        // ---- one seat group per (event, zone)
        $dupes = DB::table('seat_groups')->whereNotNull('venue_zone_id')->select('event_id', 'venue_zone_id')
            ->groupBy('event_id', 'venue_zone_id')->havingRaw('COUNT(*) > 1')->get();
        foreach ($dupes as $d) {
            $groups = DB::table('seat_groups')->where('event_id', $d->event_id)->where('venue_zone_id', $d->venue_zone_id)->get()
                ->each(fn ($g) => $g->tickets = DB::table('tickets')->where('seat_group_id', $g->id)->count())
                ->sortByDesc('tickets')->values();
            if ($groups->where('tickets', '>', 0)->count() > 1) {
                throw new RuntimeException('Event '.$d->event_id.' has several seat groups with tickets in one zone ('
                    .$groups->pluck('code')->implode(', ').'). Move their tickets into one group first.');
            }
            foreach ($groups->slice(1) as $g) {
                $this->deleteGroup($g->id);
            }
        }
        Schema::table('seat_groups', function (Blueprint $table) {
            $table->unique(['event_id', 'venue_zone_id']);
        });
        // Event seats that equal the zone's seats keep following it.
        DB::statement('UPDATE seat_groups g JOIN venue_zones z ON z.id = g.venue_zone_id SET g.follows_zone = (g.capacity = z.capacity)');
        // Forms seat online registrations in their old ticket type's seat group.
        DB::statement('UPDATE registration_forms f JOIN ticket_types t ON t.id = f.ticket_type_id SET f.seat_group_id = t.default_seat_group_id');

        // ---- seating plans are replaced by zones
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('seating_plan_id');
        });
        Schema::dropIfExists('seating_plan_ticket_types');
        Schema::dropIfExists('seating_plan_group_gates');
        Schema::dropIfExists('seating_plan_groups');
        Schema::dropIfExists('seating_plans');
    }

    private function deleteGroup(string $id): void
    {
        DB::table('seat_group_gate_access')->where('seat_group_id', $id)->delete();
        DB::table('ticket_types')->where('default_seat_group_id', $id)->update(['default_seat_group_id' => null]);
        DB::table('seat_groups')->where('id', $id)->delete();
    }

    public function down(): void
    {
        throw new RuntimeException('The seating simplification cannot be rolled back; restore a backup instead.');
    }
};

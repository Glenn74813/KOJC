<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Configuration -> Gates: the master list of gates. A venue's gate assignment (venue_gates) picks a gate from it,
 * puts it in one of the venue's zones and gives it a location; each gate at most once per venue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 30)->unique();
            $table->string('name', 120);
            $table->string('gate_type', 30)->default('entry'); // entry | exit | entry_exit | internal_checkpoint
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
        });
        Schema::table('venue_gates', function (Blueprint $table) {
            $table->foreignUlid('gate_id')->nullable()->after('venue_id')->constrained('gates')->restrictOnDelete();
            $table->unique(['venue_id', 'gate_id']);
        });

        // Every existing venue gate becomes (or joins) a master gate with the same code.
        $now = now();
        foreach (DB::table('venue_gates')->orderBy('sort_order')->get() as $vg) {
            $gateId = DB::table('gates')->where('code', $vg->gate_code)->value('id');
            if (! $gateId) {
                $gateId = strtolower((string) Str::ulid());
                DB::table('gates')->insert([
                    'id' => $gateId, 'code' => $vg->gate_code, 'name' => $vg->name, 'gate_type' => $vg->gate_type, 'sort_order' => $vg->sort_order,
                    'origin' => $vg->origin, 'row_version' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('venue_gates')->where('id', $vg->id)->update(['gate_id' => $gateId]);
        }
    }

    public function down(): void
    {
        Schema::table('venue_gates', function (Blueprint $table) {
            $table->dropUnique(['venue_id', 'gate_id']);
            $table->dropConstrainedForeignId('gate_id');
        });
        Schema::dropIfExists('gates');
    }
};

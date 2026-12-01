<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_forms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('ticket_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('status', 20)->default('active');
            $table->boolean('requires_approval')->default(false);
            $table->boolean('waitlist_enabled')->default(true);
            $table->boolean('email_required')->default(false);
            $table->unsignedSmallInteger('max_group_size')->default(1);
            $table->text('consent_text');
            $table->string('consent_version', 20)->default('1');
            $table->syncable();
        });

        Schema::create('registration_form_fields', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('form_id')->constrained('registration_forms')->cascadeOnDelete();
            $table->string('key', 60);
            $table->string('label');
            $table->string('type', 20)->default('text'); // text | textarea | select | date | number | checkbox
            $table->json('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->boolean('is_sensitive')->default(false);
            $table->string('applies_to', 20)->default('each_attendee'); // leader | each_attendee
            $table->unsignedInteger('sort_order')->default(0);
            $table->syncable();
            $table->unique(['form_id', 'key']);
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->string('uploaded_by', 26)->nullable();
            $table->string('original_filename');
            $table->string('stored_path');
            $table->string('status', 20)->default('uploaded'); // uploaded | validating | validated | committing | committed | failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('committed_rows')->default(0);
            $table->string('report_path')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->syncable();
        });

        Schema::create('registrations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('form_id')->nullable()->constrained('registration_forms')->nullOnDelete();
            $table->string('reference_code', 12)->unique();
            $table->string('type', 20)->default('individual'); // individual | group
            $table->string('channel', 20)->default('online');  // online | import | kiosk | admin
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected | waitlisted | cancelled
            $table->unsignedInteger('waitlist_position')->nullable();
            $table->string('leader_attendee_id', 26)->nullable()->index();
            $table->timestamp('consent_at')->nullable();
            $table->string('consent_version', 20)->nullable();
            $table->string('submitted_ip', 45)->nullable();
            $table->string('approved_by', 26)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejected_reason', 500)->nullable();
            $table->foreignUlid('import_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->syncable();
            $table->index(['event_id', 'status', 'waitlist_position']);
        });

        Schema::create('attendees', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('registration_id')->constrained()->cascadeOnDelete();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('search_name', 210)->index(); // lowercased "first last"
            $table->text('phone')->nullable();            // encrypted
            $table->string('phone_bidx', 64)->nullable(); // HMAC blind index
            $table->text('email')->nullable();            // encrypted
            $table->string('email_bidx', 64)->nullable();
            $table->text('custom_fields')->nullable();    // encrypted JSON
            $table->string('status', 20)->default('active');
            $table->syncable();
            $table->index(['event_id', 'phone_bidx']);
            $table->index(['event_id', 'email_bidx']);
        });
    }

    public function down(): void
    {
        foreach (['attendees', 'registrations', 'import_batches', 'registration_form_fields', 'registration_forms'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};

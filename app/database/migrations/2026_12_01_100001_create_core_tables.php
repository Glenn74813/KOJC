<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only. Never updated or deleted by application code.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('user_id', 26)->nullable()->index();
            $table->string('device_id', 26)->nullable()->index();
            $table->string('event_id', 26)->nullable()->index();
            $table->string('action', 80)->index();
            $table->string('subject_type', 120)->nullable();
            $table->string('subject_id', 26)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('origin', 60);
            $table->timestamp('created_at')->index();
            $table->timestamp('synced_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('event_id', 26)->nullable();
            $table->string('key', 120);
            $table->json('value')->nullable();
            $table->string('updated_by', 26)->nullable();
            $table->syncable();
            $table->unique(['event_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('audit_logs');
    }
};

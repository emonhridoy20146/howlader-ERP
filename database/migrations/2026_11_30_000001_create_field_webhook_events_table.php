<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive outbox for change webhooks to the field system (docs/field-api/README.md, "Change webhooks").
 * Holds ids only (no names, phones or amounts). No existing table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 64);
            // type + "|" + main entity id; used to coalesce repeated changes to the same record.
            $table->string('dedupe_key', 120);
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->dateTime('sent_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('created_at', 6);

            $table->index(['dedupe_key', 'sent_at']);
            $table->index(['sent_at', 'next_attempt_at']);
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_webhook_events');
    }
};

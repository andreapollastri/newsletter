<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Automations talk to other systems.
 *
 * In: an automation can start when an **event** arrives for a subscriber — sent through the API, or
 * to the automation's own secret address (its incoming webhook). Events are kept per subscriber.
 *
 * Out: a step can **call a webhook**; every call is signed with the automation's secret and kept in
 * a log with what the other side answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriber_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('subscriber_id')->constrained('subscribers')->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('payload')->nullable();
            $table->string('source', 10);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['name', 'created_at']);
            $table->index(['subscriber_id', 'created_at']);
        });

        Schema::table('automations', function (Blueprint $table): void {
            $table->string('trigger_event', 60)->nullable();
            // The secret part of the address other systems post to, and where the email is in what they send.
            $table->string('webhook_token', 64)->nullable()->unique();
            $table->string('webhook_email_path', 120)->nullable();
            // Signs what the "call a webhook" steps send.
            $table->string('signing_secret', 64)->nullable();
        });

        Schema::table('automation_runs', function (Blueprint $table): void {
            // The event that let the person in: handed on to the webhooks the run calls.
            $table->foreignId('subscriber_event_id')->nullable()->constrained('subscriber_events')->nullOnDelete();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignUuid('subscriber_id')->nullable()->constrained('subscribers')->nullOnDelete();
            $table->unsignedSmallInteger('step');
            $table->string('url', 500);
            $table->string('status', 10)->default('pending');
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();

            $table->index(['automation_id', 'id']);
        });

        foreach (DB::table('automations')->pluck('id') as $id) {
            DB::table('automations')->where('id', $id)->update(['webhook_token' => Str::random(40), 'signing_secret' => Str::random(40)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');

        Schema::table('automation_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('subscriber_event_id');
        });

        Schema::table('automations', function (Blueprint $table): void {
            $table->dropUnique(['webhook_token']);
            $table->dropColumn(['trigger_event', 'webhook_token', 'webhook_email_path', 'signing_secret']);
        });

        Schema::dropIfExists('subscriber_events');
    }
};

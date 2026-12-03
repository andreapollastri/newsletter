<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What 3.0 adds around a message and around the person who receives it: language, pause and reason
 * for leaving on subscribers, topics people can choose on tags, preheader, sender, plain text and
 * pause on messages, what the provider says about a delivery, and what an open or a click tells
 * beyond the fact that it happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscribers', function (Blueprint $table): void {
            $table->string('locale', 5)->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->string('unsubscribe_reason', 40)->nullable();
            $table->string('unsubscribe_comment', 500)->nullable();
            $table->boolean('do_not_track')->default(false);
        });

        Schema::table('tags', function (Blueprint $table): void {
            $table->boolean('is_public')->default(false);
        });

        Schema::create('sender_identities', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('reply_to')->nullable();
            $table->string('verification_token', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->string('preheader')->nullable();
            $table->foreignId('sender_identity_id')->nullable()->constrained('sender_identities')->nullOnDelete();
            $table->longText('text_content')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::table('message_sends', function (Blueprint $table): void {
            $table->string('provider_message_id')->nullable()->index();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('complained_at')->nullable();
        });

        Schema::table('message_opens', function (Blueprint $table): void {
            $table->unsignedInteger('opens_total')->default(1);
            $table->timestamp('last_opened_at')->nullable();
            $table->boolean('is_machine')->default(false);
            $table->string('client', 40)->nullable();
            $table->string('device', 20)->nullable();
            $table->string('os', 30)->nullable();
        });

        Schema::table('message_clicks', function (Blueprint $table): void {
            $table->unsignedInteger('clicks_total')->default(1);
            $table->timestamp('last_clicked_at')->nullable();
            $table->boolean('is_machine')->default(false);
            $table->string('client', 40)->nullable();
            $table->string('device', 20)->nullable();
            $table->string('os', 30)->nullable();
        });

        DB::table('message_opens')->whereNull('last_opened_at')->update(['last_opened_at' => DB::raw('opened_at')]);
        DB::table('message_clicks')->whereNull('last_clicked_at')->update(['last_clicked_at' => DB::raw('clicked_at')]);
    }

    public function down(): void
    {
        Schema::table('message_clicks', function (Blueprint $table): void {
            $table->dropColumn(['clicks_total', 'last_clicked_at', 'is_machine', 'client', 'device', 'os']);
        });

        Schema::table('message_opens', function (Blueprint $table): void {
            $table->dropColumn(['opens_total', 'last_opened_at', 'is_machine', 'client', 'device', 'os']);
        });

        Schema::table('message_sends', function (Blueprint $table): void {
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn(['provider_message_id', 'delivered_at', 'complained_at']);
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sender_identity_id');
            $table->dropColumn(['preheader', 'text_content', 'paused_at', 'cancelled_at']);
        });

        Schema::dropIfExists('sender_identities');

        Schema::table('tags', function (Blueprint $table): void {
            $table->dropColumn('is_public');
        });

        Schema::table('subscribers', function (Blueprint $table): void {
            $table->dropColumn(['locale', 'paused_until', 'unsubscribe_reason', 'unsubscribe_comment', 'do_not_track']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The services newsletters leave through — SMTP, Amazon SES, Resend, Mailgun, Postmark, Brevo,
 * Cloudflare, sendmail — in the order they are tried, each with the credits it has and the way it
 * reports bounces back: a webhook, or a mailbox read over IMAP or POP3.
 *
 * Credentials are stored encrypted with the application key. Every send remembers the provider
 * it left through.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('driver', 20);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('sends')->default(true);
            $table->text('settings')->nullable();

            // Credits: null means no limit. A period of a day or a month starts again by itself.
            $table->unsignedInteger('credits')->nullable();
            $table->string('credits_period', 10)->default('total');
            $table->unsignedInteger('credits_used')->default(0);
            $table->timestamp('credits_period_started_at')->nullable();

            // Health: after too many failures in a row the provider is skipped for a while.
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->timestamp('paused_until')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();

            // Bounces: none, a webhook of the provider, or a mailbox.
            $table->string('bounces', 10)->default('none');
            $table->string('webhook_token', 64)->unique();
            $table->text('bounce_settings')->nullable();
            $table->json('mailbox_state')->nullable();
            $table->timestamp('bounces_checked_at')->nullable();
            $table->text('bounces_error')->nullable();

            $table->timestamps();

            $table->index(['sends', 'position']);
        });

        Schema::table('message_sends', function (Blueprint $table): void {
            $table->foreignId('mail_provider_id')->nullable()->constrained('mail_providers')->nullOnDelete();
            // How many emails each provider carried lately, without reading the whole table.
            $table->index(['mail_provider_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::table('message_sends', function (Blueprint $table): void {
            $table->dropForeign(['mail_provider_id']);
            $table->dropIndex(['mail_provider_id', 'sent_at']);
            $table->dropColumn('mail_provider_id');
        });

        Schema::dropIfExists('mail_providers');
    }
};

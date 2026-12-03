<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Proof of consent, the suppression list and the mark of an erased subscriber.
 *
 * People who subscribed before 3.0 get a consent row dated at their confirmation and flagged as
 * "proof not captured": evidence that was never collected is not invented.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('subscriber_id')->constrained()->cascadeOnDelete();
            $table->string('source', 32);
            $table->boolean('proof_captured')->default(false);
            $table->text('wording')->nullable();

            // What the person did: asked (the form), then confirmed (the link in the email).
            $table->timestamp('requested_at')->nullable();
            $table->string('request_ip', 45)->nullable();
            $table->string('request_user_agent', 512)->nullable();
            $table->timestamp('granted_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();

            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_source', 32)->nullable();
            $table->timestamps();

            $table->index(['subscriber_id', 'revoked_at']);
        });

        Schema::create('suppressions', function (Blueprint $table): void {
            $table->id();
            // A keyed hash of the address: the list can say "never again" without keeping the address.
            $table->char('email_hash', 64)->unique();
            $table->string('reason', 32);
            $table->string('note')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('subscribers', function (Blueprint $table): void {
            $table->timestamp('erased_at')->nullable();
        });

        // The key of the hashes lives with the data, so it survives a change of APP_KEY and travels
        // with a backup.
        // Asked to the table itself: what this process remembers of the settings may be older than it.
        if (DB::table('settings')->where('key', 'privacy.suppression_key')->doesntExist()) {
            Settings::set('privacy.suppression_key', Str::random(64));
        }

        $now = now();

        DB::table('subscribers')->whereNotNull('confirmed_at')->orderBy('id')->chunk(500, function ($subscribers) use ($now): void {
            DB::table('consents')->insert($subscribers->map(fn (object $subscriber): array => [
                'subscriber_id' => $subscriber->id,
                'source' => 'legacy',
                'proof_captured' => false,
                'granted_at' => $subscriber->confirmed_at,
                'revoked_at' => $subscriber->status === 'confirmed' ? null : ($subscriber->unsubscribed_at ?? $subscriber->updated_at),
                'revoked_source' => $subscriber->status === 'confirmed' ? null : 'legacy',
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::table('subscribers', function (Blueprint $table): void {
            $table->dropColumn('erased_at');
        });
        Schema::dropIfExists('suppressions');
        Schema::dropIfExists('consents');
    }
};

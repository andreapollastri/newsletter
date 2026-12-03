<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Codes by email are a second factor again, as in version 2.
 *
 * The upgrade to 3.0 could not carry them over: whoever used them was asked to set up an authenticator
 * app or a passkey at the next sign-in (`two_factor_setup_required`). Those who have not done it yet get
 * their codes by email back, and are no longer held at the door.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('email_two_factor_at')->nullable();
        });

        DB::table('users')
            ->where('two_factor_setup_required', true)
            ->whereNull('two_factor_confirmed_at')
            ->when(Schema::hasTable('passkeys'), fn ($query) => $query->whereNotIn('id', DB::table('passkeys')->select('user_id')))
            ->update(['email_two_factor_at' => now(), 'two_factor_setup_required' => false]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_two_factor_at');
        });
    }
};

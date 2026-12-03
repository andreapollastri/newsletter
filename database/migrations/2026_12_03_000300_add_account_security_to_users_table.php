<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\RecoveryCode;

/**
 * Account security of 3.0 (Fortify two-factor authentication, passkeys, invitations, suspension)
 * and the move of the second factor configured in 2.x.
 *
 * 2.x (Filament) kept the authenticator secret in `app_authentication_secret` as an encrypted
 * string, the recovery codes as bcrypt hashes and, alternatively, sent codes by email.
 * - The secret is re-encrypted the way Fortify reads it: the same authenticator app keeps working.
 * - Recovery codes cannot be read back from their hashes: new ones are generated.
 * - Email codes do not exist any more: those users must set up an authenticator app or a passkey
 *   at their next sign-in (`two_factor_setup_required`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->boolean('two_factor_setup_required')->default(false);
            $table->string('timezone', 64)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->string('invitation_token', 64)->nullable()->unique();
        });

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('credential_id')->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        if (! Schema::hasColumn('users', 'app_authentication_secret')) {
            return;
        }

        $moved = [];
        $required = [];

        DB::table('users')
            ->where(fn ($query) => $query->whereNotNull('app_authentication_secret')->orWhere('has_email_authentication', true))
            ->orderBy('id')
            ->get(['id', 'email', 'app_authentication_secret', 'has_email_authentication'])
            ->each(function (object $user) use (&$moved, &$required): void {
                $secret = null;
                if ($user->app_authentication_secret !== null) {
                    try {
                        $secret = Crypt::decryptString($user->app_authentication_secret);
                    } catch (DecryptException) {
                        $secret = null;
                    }
                }

                if ($secret === null || $secret === '') {
                    DB::table('users')->where('id', $user->id)->update(['two_factor_setup_required' => true]);
                    $required[] = $user->email;

                    return;
                }

                DB::table('users')->where('id', $user->id)->update([
                    'two_factor_secret' => Crypt::encrypt($secret),
                    'two_factor_recovery_codes' => Crypt::encrypt(json_encode(array_map(fn (): string => RecoveryCode::generate(), range(1, 8)))),
                    'two_factor_confirmed_at' => now(),
                ]);
                $moved[] = $user->email;
            });

        if ($moved !== [] || $required !== []) {
            DB::table('settings')->updateOrInsert(
                ['key' => 'upgrade.two_factor'],
                ['value' => json_encode(['moved' => $moved, 'setup_required' => $required]), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['invitation_token']);
            $table->dropColumn([
                'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_setup_required',
                'timezone', 'last_login_at', 'suspended_at', 'invited_at', 'invitation_token',
            ]);
        });
    }
};

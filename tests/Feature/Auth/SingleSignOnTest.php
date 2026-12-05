<?php

namespace Tests\Feature\Auth;

use App\Models\Activity;
use App\Models\SsoIdentity;
use App\Models\SsoProvider;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Settings;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\Support\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Sign-in through an OpenID Connect provider, against a fake one that enforces PKCE and signs its
 * ID tokens with a real key.
 */
class SingleSignOnTest extends TestCase
{
    use RefreshDatabase;

    private FakeIdentityProvider $idp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idp = FakeIdentityProvider::start();
    }

    private function provider(array $attributes = []): SsoProvider
    {
        return SsoProvider::factory()->create(['slug' => 'acme', 'name' => 'Acme ID', ...$attributes]);
    }

    /**
     * Goes to the provider and comes back, as the browser would.
     */
    private function signInThrough(SsoProvider $provider): TestResponse
    {
        $redirect = $this->get("/auth/sso/{$provider->slug}")->assertRedirectContains(FakeIdentityProvider::ISSUER.'/authorize');
        $this->idp->receive((string) $redirect->headers->get('Location'));

        return $this->get("/auth/sso/{$provider->slug}/callback?".http_build_query(['code' => 'code-1', 'state' => $this->idp->state()]));
    }

    private function assertRefused(TestResponse $response, string $reason, string $target = '/login'): void
    {
        $response->assertRedirect($target)->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertSame($reason, Activity::query()->where('event', 'auth.sso-failed')->latest('id')->firstOrFail()->properties['reason']);
    }

    public function test_the_sign_in_page_offers_the_enabled_providers(): void
    {
        $this->provider();
        SsoProvider::factory()->disabled()->create(['slug' => 'old', 'name' => 'Old directory']);

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('auth/login')
            ->where('providers', [['slug' => 'acme', 'name' => 'Acme ID', 'preset' => 'custom']])
            ->where('ssoOnly', false)
            ->where('passwordSignIn', true));

        $this->get('/auth/sso/old')->assertNotFound();
        $this->get('/auth/sso/unknown')->assertNotFound();
    }

    public function test_the_browser_is_sent_to_the_provider_with_pkce_state_and_nonce(): void
    {
        $provider = $this->provider(['scopes' => 'openid email groups']);

        $redirect = $this->get('/auth/sso/acme');
        $query = $this->idp->receive((string) $redirect->headers->get('Location'));

        $this->assertStringStartsWith(FakeIdentityProvider::ISSUER.'/authorize?', (string) $redirect->headers->get('Location'));
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('newsletter', $query['client_id']);
        $this->assertSame($provider->callbackUrl(), $query['redirect_uri']);
        $this->assertSame('https://localhost/auth/sso/acme/callback', $query['redirect_uri']);
        $this->assertSame('openid email groups', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(43, strlen($query['code_challenge']));
        $this->assertGreaterThanOrEqual(32, strlen($query['state']));
        $this->assertGreaterThanOrEqual(32, strlen($query['nonce']));
        $this->assertNotSame($query['state'], $query['nonce']);
    }

    public function test_a_person_with_an_account_signs_in_and_is_tied_to_the_provider_by_verified_email(): void
    {
        $user = User::factory()->manager()->create(['email' => 'Ada@Example.com']);
        $provider = $this->provider();

        $this->signInThrough($provider)->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);

        $identity = SsoIdentity::query()->sole();
        $this->assertSame([$user->id, 'acme', 'subject-ada', 'ada@example.com'], [$identity->user_id, $identity->provider, $identity->subject, $identity->email]);

        // The code was traded with the PKCE verifier and the client's secret, sent in the form.
        $this->assertCount(1, $this->idp->tokenRequests);
        $this->assertSame('authorization_code', $this->idp->tokenRequests[0]['grant_type']);
        $this->assertSame('code-1', $this->idp->tokenRequests[0]['code']);
        $this->assertSame('provider-secret', $this->idp->tokenRequests[0]['client_secret']);
        $this->assertSame('https://localhost/auth/sso/acme/callback', $this->idp->tokenRequests[0]['redirect_uri']);

        $events = Activity::query()->where('log_name', 'access')->orderBy('id')->pluck('event')->all();
        $this->assertSame(['auth.sso-linked', 'auth.sso-login'], $events);
        $this->assertSame('acme', Activity::query()->where('event', 'auth.sso-login')->sole()->properties['provider']);
    }

    public function test_later_sign_ins_follow_the_subject_not_the_email(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $other = User::factory()->create(['email' => 'grace@example.com']);
        $provider = $this->provider();

        $this->signInThrough($provider);
        $this->post('/logout');

        // The provider now reports the address of another account for the same person.
        $this->idp->person['email'] = 'grace@example.com';
        $this->signInThrough($provider)->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, SsoIdentity::query()->count());
        $this->assertSame(0, SsoIdentity::query()->where('user_id', $other->id)->count());
    }

    public function test_an_email_the_provider_does_not_vouch_for_finds_no_account(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->idp->person['email_verified'] = false;

        $this->assertRefused($this->signInThrough($this->provider()), 'no-verified-email');
        $this->assertSame(0, SsoIdentity::query()->count());
    }

    public function test_a_provider_trusted_for_its_addresses_does_not_need_the_verified_flag(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        unset($this->idp->person['email_verified']);

        $this->signInThrough($this->provider(['trust_email' => true]))->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_someone_without_an_account_is_refused_unless_the_provider_creates_accounts(): void
    {
        $this->assertRefused($this->signInThrough($this->provider()), 'no-account');
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_account_is_created_at_first_sign_in_with_the_role_of_the_provider(): void
    {
        User::factory()->create();
        $this->idp->person['locale'] = 'it-IT';

        $this->signInThrough($this->provider(['create_users' => true, 'default_role' => Permissions::ANALYST]))->assertRedirect('/');

        $user = User::query()->where('email', 'ada@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertSame('it', $user->locale);
        $this->assertSame(Permissions::ANALYST, $user->roleName());
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->hasPendingInvitation());
        $this->assertSame('acme', Activity::query()->where('event', 'users.created-by-sso')->sole()->properties['provider']);
    }

    public function test_only_the_allowed_domains_get_in(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider(['create_users' => true, 'allowed_domains' => ['acme.test', 'Acme.org']]);

        $this->assertRefused($this->signInThrough($provider), 'domain-not-allowed');

        $this->idp->person = ['sub' => 'subject-grace', 'email' => 'Grace@ACME.org', 'email_verified' => true, 'name' => 'Grace'];
        $this->signInThrough($provider)->assertRedirect('/');

        $this->assertSame('grace@acme.org', auth()->user()->email);
    }

    public function test_groups_choose_the_role_and_the_first_rule_that_matches_wins(): void
    {
        User::factory()->create();
        Role::findOrCreate('Reviewer', Permissions::GUARD);
        $provider = $this->provider([
            'create_users' => true,
            'default_role' => Permissions::EDITOR,
            'role_claim' => 'groups',
            'role_map' => [
                ['value' => 'newsletter-admins', 'role' => Permissions::ADMINISTRATOR],
                ['value' => 'marketing', 'role' => Permissions::MANAGER],
                ['value' => 'reviewers', 'role' => 'Reviewer'],
            ],
        ]);

        $this->idp->person['groups'] = ['reviewers', 'marketing', 'everyone'];
        $this->signInThrough($provider);
        $ada = User::query()->where('email', 'ada@example.com')->sole();
        $this->assertSame(Permissions::MANAGER, $ada->roleName());
        $this->post('/logout');

        // Without "follow the provider", later changes of the groups leave the role alone.
        $this->idp->person['groups'] = ['newsletter-admins'];
        $this->signInThrough($provider);
        $this->assertSame(Permissions::MANAGER, $ada->fresh()->roleName());
        $this->post('/logout');

        $provider->update(['sync_roles' => true]);
        $this->signInThrough($provider);
        $this->assertSame(Permissions::ADMINISTRATOR, $ada->fresh()->roleName());
        $this->assertEquals(['from' => 'Manager', 'to' => 'Administrator', 'provider' => 'acme'], Activity::query()->where('event', 'users.role-changed')->sole()->properties->all());
        $this->post('/logout');

        // No rule matches: the role stays, it does not fall back to the default.
        $this->idp->person['groups'] = ['everyone'];
        $this->signInThrough($provider);
        $this->assertSame(Permissions::ADMINISTRATOR, $ada->fresh()->roleName());
    }

    public function test_the_last_administrator_is_never_demoted_by_the_provider(): void
    {
        $admin = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider(['sync_roles' => true, 'role_claim' => 'groups', 'role_map' => [['value' => 'writers', 'role' => Permissions::EDITOR]]]);
        $this->idp->person['groups'] = ['writers'];

        $this->signInThrough($provider)->assertRedirect('/');
        $this->assertSame(Permissions::ADMINISTRATOR, $admin->fresh()->roleName());
        $this->post('/logout');

        User::factory()->create();
        $this->signInThrough($provider);
        $this->assertSame(Permissions::EDITOR, $admin->fresh()->roleName());
    }

    public function test_a_suspended_account_is_refused(): void
    {
        User::factory()->create(['email' => 'ada@example.com'])->forceFill(['suspended_at' => now()])->save();

        $this->assertRefused($this->signInThrough($this->provider()), 'suspended');
    }

    public function test_signing_in_through_the_provider_accepts_a_pending_invitation(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->forceFill(['invitation_token' => hash('sha256', 'secret'), 'invited_at' => now(), 'email_verified_at' => null])->save();

        $this->signInThrough($this->provider())->assertRedirect('/');

        $this->assertFalse($user->fresh()->hasPendingInvitation());
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function forgedTokens(): array
    {
        return [
            'made for another sign-in (nonce)' => ['nonce', 'id-token:nonce'],
            'made for another application (audience)' => ['audience', 'id-token:audience'],
            'several audiences without naming us as authorised party' => ['audiences', 'id-token:audience'],
            'authorised party is another application' => ['azp', 'id-token:audience'],
            'issued by somebody else' => ['issuer', 'id-token:issuer'],
            'expired' => ['expired', 'id-token:signature-or-time'],
            'no expiry at all' => ['no-expiry', 'id-token:no-expiry'],
            'signed with a key the provider does not publish' => ['other-key', 'id-token:unknown-key'],
            'signed with another key under the published key id' => ['wrong-signature', 'id-token:signature-or-time'],
            'not signed (alg none)' => ['none', 'id-token:algorithm'],
            'HMAC with the public key as the secret' => ['hmac', 'id-token:algorithm'],
            'no subject' => ['no-subject', 'id-token:subject'],
            'not a token' => ['garbage', 'id-token:malformed'],
        ];
    }

    #[DataProvider('forgedTokens')]
    public function test_a_token_that_does_not_check_out_signs_nobody_in(string $forgery, string $reason): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider();

        $redirect = $this->get('/auth/sso/acme');
        $this->idp->receive((string) $redirect->headers->get('Location'));

        $encode = fn (array $part): string => JWT::urlsafeB64Encode((string) json_encode($part));

        match ($forgery) {
            'nonce' => $this->idp->tamper = ['nonce' => 'another-nonce'],
            'audience' => $this->idp->tamper = ['aud' => 'another-application'],
            'audiences' => $this->idp->tamper = ['aud' => ['newsletter', 'another-application']],
            'azp' => $this->idp->tamper = ['azp' => 'another-application'],
            'issuer' => $this->idp->tamper = ['iss' => 'https://evil.example.test'],
            'expired' => $this->idp->tamper = ['iat' => time() - 7200, 'exp' => time() - 3600],
            'no-expiry' => $this->idp->tamper = ['exp' => null],
            'other-key' => $this->idp->signWithKeyId = 'key-unknown',
            'wrong-signature' => $this->idp->forgedIdToken = (function () use ($encode): string {
                $this->idp->signWithKeyId = 'key-of-the-attacker';
                [, $payload, $signature] = explode('.', $this->idp->idToken());

                return $encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'key-1']).".{$payload}.{$signature}";
            })(),
            'none' => $this->idp->forgedIdToken = $encode(['alg' => 'none', 'typ' => 'JWT']).'.'.$encode($this->idp->claims()).'.',
            'hmac' => $this->idp->forgedIdToken = JWT::encode($this->idp->claims(), $this->idp->publicKeyPem(), 'HS256', 'key-1'),
            'no-subject' => $this->idp->tamper = ['sub' => null],
            'garbage' => $this->idp->forgedIdToken = 'not-a-token',
        };

        $response = $this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $this->idp->state()]));

        $this->assertRefused($response, $reason);
        $this->assertSame(0, SsoIdentity::query()->count());
        $this->assertNotNull($provider->fresh());
    }

    public function test_a_valid_token_with_several_audiences_is_accepted_when_we_are_the_authorised_party(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->idp->tamper = ['aud' => ['newsletter', 'another-application'], 'azp' => 'newsletter'];

        $this->signInThrough($this->provider())->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_coming_back_with_a_wrong_missing_or_reused_state_is_refused(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();

        // Nothing was started in this browser.
        $this->assertRefused($this->get('/auth/sso/acme/callback?code=code-1&state=made-up'), 'state');

        $this->get('/auth/sso/acme');
        $this->assertRefused($this->get('/auth/sso/acme/callback?code=code-1&state=made-up'), 'state');

        // A failed attempt cannot be retried with the right state: the attempt is spent.
        $redirect = $this->get('/auth/sso/acme');
        $this->idp->receive((string) $redirect->headers->get('Location'));
        $state = $this->idp->state();
        $this->get('/auth/sso/acme/callback?code=code-1&state=wrong');
        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $state])), 'state');

        $this->assertSame([], $this->idp->tokenRequests);
    }

    public function test_an_attempt_expires_after_ten_minutes(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();

        $redirect = $this->get('/auth/sso/acme');
        $this->idp->receive((string) $redirect->headers->get('Location'));

        $this->travel(11)->minutes();

        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $this->idp->state()])), 'state');
    }

    public function test_an_error_from_the_provider_or_a_rejected_code_is_reported(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->provider();

        $redirect = $this->get('/auth/sso/acme');
        $this->idp->receive((string) $redirect->headers->get('Location'));
        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['error' => 'access_denied', 'state' => $this->idp->state()])), 'provider-error:access_denied');

        // A code traded with a verifier that does not match the challenge: the provider says no.
        $redirect = $this->get('/auth/sso/acme');
        $this->idp->receive((string) $redirect->headers->get('Location'));
        $state = $this->idp->state();
        $this->idp->receive(FakeIdentityProvider::ISSUER.'/authorize?code_challenge=somebody-elses-challenge');
        $this->assertRefused($this->get('/auth/sso/acme/callback?'.http_build_query(['code' => 'code-1', 'state' => $state])), 'token-rejected:invalid_grant');
    }

    public function test_the_email_is_read_from_userinfo_when_the_token_has_none(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        unset($this->idp->person['email'], $this->idp->person['email_verified']);
        $this->idp->userInfo = ['sub' => 'subject-ada', 'email' => 'ada@example.com', 'email_verified' => true];

        $this->signInThrough($this->provider())->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_userinfo_about_somebody_else_is_ignored(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        unset($this->idp->person['email'], $this->idp->person['email_verified']);
        $this->idp->userInfo = ['sub' => 'another-subject', 'email' => 'ada@example.com', 'email_verified' => true];

        $this->assertRefused($this->signInThrough($this->provider()), 'no-verified-email');
    }

    public function test_keys_are_fetched_again_when_the_provider_changes_them(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider();

        $this->signInThrough($provider)->assertRedirect('/');
        $this->post('/logout');
        $this->assertSame(1, $this->idp->jwksRequests);

        $this->idp->keyId = 'key-2';
        $this->signInThrough($provider)->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(2, $this->idp->jwksRequests);
    }

    public function test_a_provider_that_describes_another_issuer_or_is_not_on_https_is_refused(): void
    {
        $this->provider();
        $this->idp->discovery['issuer'] = 'https://somewhere-else.example.test';

        $this->get('/auth/sso/acme')->assertRedirect('/login')->assertSessionHasErrors('sso');
        $this->assertSame('issuer-mismatch', Activity::query()->where('event', 'auth.sso-failed')->sole()->properties['reason']);

        SsoProvider::factory()->create(['slug' => 'plain', 'issuer' => 'http://idp.example.test']);
        $this->get('/auth/sso/plain')->assertRedirect('/login')->assertSessionHasErrors('sso');
        $this->assertSame('insecure-url', Activity::query()->where('event', 'auth.sso-failed')->latest('id')->firstOrFail()->properties['reason']);

        Http::assertNotSent(fn ($request): bool => str_starts_with($request->url(), 'http://'));
    }

    public function test_the_provider_answers_for_the_second_factor_unless_told_otherwise(): void
    {
        Settings::set('security.require_two_factor', true);
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->signInThrough($this->provider())->assertRedirect('/');
        $this->get('/')->assertOk();
        $this->post('/logout');

        // The same person with a password is held until a second factor is set up.
        $this->actingAs($user)->get('/')->assertRedirect('/account/security');
    }

    public function test_our_authenticator_code_is_asked_when_the_provider_is_set_up_for_it(): void
    {
        $secret = (new Google2FA)->generateSecretKey();
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->forceFill(['two_factor_secret' => Crypt::encrypt($secret), 'two_factor_confirmed_at' => now()])->save();

        $this->signInThrough($this->provider(['requires_second_factor' => true]))->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/')->assertRedirect('/login');

        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, Activity::query()->where('event', 'auth.sso-login')->count());
    }

    public function test_with_single_sign_on_only_passwords_are_left_to_administrators(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.com', 'password' => 'Secret-Passw0rd!']);
        $editor = User::factory()->editor()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        $provider = $this->provider();
        Settings::set('sso.only', true);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('ssoOnly', true)->where('passwordSignIn', false));
        $this->get('/login?local=1')->assertInertia(fn (Assert $page) => $page->where('ssoOnly', true)->where('passwordSignIn', true));

        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // A session opened before the rule (or with a passkey) ends at the next page.
        $this->actingAs($editor)->get('/')->assertRedirect('/login')->assertSessionHasErrors('sso');
        $this->assertGuest();

        $this->signInThrough($provider)->assertRedirect('/');
        $this->assertAuthenticatedAs($editor);
        $this->get('/messages')->assertOk();
        $this->post('/logout');

        $this->post('/login', ['email' => 'admin@example.com', 'password' => 'Secret-Passw0rd!'])->assertRedirect('/');
        $this->assertAuthenticatedAs($admin);
        $this->get('/')->assertOk();
    }

    public function test_single_sign_on_only_does_not_lock_everybody_out_when_no_provider_is_left(): void
    {
        $editor = User::factory()->editor()->create(['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!']);
        Settings::set('sso.only', true);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('ssoOnly', false)->where('passwordSignIn', true));
        $this->post('/login', ['email' => 'ada@example.com', 'password' => 'Secret-Passw0rd!'])->assertRedirect('/');
        $this->assertAuthenticatedAs($editor);
    }

    public function test_signing_out_ends_the_session_at_the_provider_when_asked(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->signInThrough($this->provider(['logout_at_provider' => true]));

        $response = $this->post('/logout', [], ['X-Inertia' => 'true']);

        $this->assertGuest();
        $response->assertStatus(409);
        $location = (string) $response->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith(FakeIdentityProvider::ISSUER.'/logout?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('newsletter', $query['client_id']);
        $this->assertSame('https://localhost/login', $query['post_logout_redirect_uri']);
        $this->assertCount(3, explode('.', $query['id_token_hint']));
    }

    public function test_signing_out_stays_here_for_other_providers_and_for_password_sessions(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->signInThrough($this->provider());
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
    }

    public function test_coming_back_from_the_provider_confirms_it_is_still_you(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $provider = $this->provider();
        $this->signInThrough($provider);

        // Three hours later the protected pages ask again.
        $this->travel(4)->hours();
        $this->get('/account/security')->assertRedirect('/user/confirm-password');
        $this->get('/user/confirm-password')->assertInertia(fn (Assert $page) => $page
            ->component('auth/confirm-password')
            ->where('provider', ['slug' => 'acme', 'name' => 'Acme ID']));

        $this->signInThrough($provider)->assertRedirect('/account/security');
        $this->assertAuthenticatedAs($user);
        $this->get('/account/security')->assertOk();
        $this->assertSame(1, Activity::query()->where('event', 'auth.sso-login')->count());
    }

    public function test_coming_back_as_somebody_else_does_not_switch_account(): void
    {
        $user = User::factory()->create(['email' => 'grace@example.com']);
        User::factory()->create(['email' => 'ada@example.com']);

        $response = $this->actingAs($user)->signInThrough($this->provider());

        $response->assertRedirect()->assertSessionHasErrors('sso');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('other-account', Activity::query()->where('event', 'auth.sso-failed')->sole()->properties['reason']);
    }

    public function test_a_provider_described_in_the_environment_works_without_being_saved(): void
    {
        config(['sso.provider' => [
            'slug' => 'company',
            'name' => 'Company login',
            'issuer' => FakeIdentityProvider::ISSUER,
            'client_id' => 'newsletter',
            'client_secret' => 'environment-secret',
            'create_users' => true,
            'allowed_domains' => 'example.com, example.org',
            'default_role' => Permissions::MANAGER,
            'role_claim' => 'roles',
            'role_map' => 'editors='.Permissions::EDITOR.', bad rule,=nothing',
            'sync_roles' => true,
        ]]);
        User::factory()->create();

        $this->assertSame([['value' => 'editors', 'role' => Permissions::EDITOR]], SsoProvider::fromEnvironment()->role_map);
        $this->assertSame(['roles', true], [SsoProvider::fromEnvironment()->role_claim, SsoProvider::fromEnvironment()->sync_roles]);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('providers.0.slug', 'company')->where('providers.0.name', 'Company login'));

        $this->signInThrough(SsoProvider::fromEnvironment())->assertRedirect('/');

        $this->assertSame(Permissions::MANAGER, auth()->user()->roleName());
        $this->assertSame('environment-secret', $this->idp->tokenRequests[0]['client_secret']);
        $this->assertSame('company', SsoIdentity::query()->sole()->provider);
        $this->assertSame(0, SsoProvider::query()->count());
    }

    public function test_a_client_without_a_secret_relies_on_pkce_alone(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->signInThrough($this->provider(['client_secret' => null]))->assertRedirect('/');

        $this->assertArrayNotHasKey('client_secret', $this->idp->tokenRequests[0]);
        $this->assertSame('newsletter', $this->idp->tokenRequests[0]['client_id']);
        $this->assertNull($this->idp->tokenRequests[0]['authorization']);
    }

    public function test_the_secret_goes_in_the_authorization_header_for_providers_that_only_take_it_there(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $this->idp->discovery['token_endpoint_auth_methods_supported'] = ['client_secret_basic'];

        $this->signInThrough($this->provider(['client_secret' => 'p@ss:word/+']))->assertRedirect('/');

        $this->assertArrayNotHasKey('client_secret', $this->idp->tokenRequests[0]);
        $this->assertSame('Basic '.base64_encode('newsletter:'.rawurlencode('p@ss:word/+')), $this->idp->tokenRequests[0]['authorization']);
    }

    public function test_a_person_unties_their_account_from_a_provider(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $other = User::factory()->create();
        $this->signInThrough($this->provider());
        $foreign = SsoIdentity::query()->create(['user_id' => $other->id, 'provider' => 'acme', 'subject' => Str::random(8)]);

        $this->get('/account/security')->assertInertia(fn (Assert $page) => $page
            ->has('identities', 1)
            ->where('identities.0.provider', 'Acme ID')
            ->where('identities.0.email', 'ada@example.com'));

        $this->delete("/account/sign-ins/{$foreign->id}")->assertNotFound();
        $this->delete('/account/sign-ins/'.SsoIdentity::query()->where('user_id', $user->id)->sole()->id)->assertRedirect();

        $this->assertSame([$other->id], SsoIdentity::query()->pluck('user_id')->all());
        $this->assertSame(1, Activity::query()->where('event', 'auth.sso-unlinked')->count());
    }
}

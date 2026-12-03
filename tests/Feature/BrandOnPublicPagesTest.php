<?php

namespace Tests\Feature;

use App\Mail\PreferencesLink;
use App\Mail\SubscriptionConfirmation;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\BrandKit;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public pages (sign-up, confirmation, unsubscribe, preferences) and the emails they send wear
 * the brand kit: colours, font, corners and logo.
 */
class BrandOnPublicPagesTest extends TestCase
{
    use RefreshDatabase;

    private const array BRAND = ['accent' => '#b45309', 'secondary' => '#0f172a', 'text' => '#292524', 'background' => '#f5efe6', 'surface' => '#fffdf8', 'font' => 'georgia', 'radius' => 12, 'logo_url' => 'https://cdn.example.com/acme-logo.png'];

    protected function setUp(): void
    {
        parent::setUp();

        Settings::set('subscribe.public', true);
    }

    public function test_the_pages_take_the_colours_font_corners_and_logo_of_the_brand_kit(): void
    {
        Settings::set('brand', self::BRAND);
        Settings::set('organisation.name', 'Acme Coffee');

        $this->get('/subscribe')->assertOk()
            ->assertSee('--bg: #f5efe6;', false)
            ->assertSee('--card: #fffdf8;', false)
            ->assertSee('--accent: #b45309;', false)
            ->assertSee('--accent-text: #ffffff;', false)
            ->assertSee('--radius: 12px;', false)
            ->assertSee('--font: Georgia', false)
            ->assertSee('<img class="logo" src="https://cdn.example.com/acme-logo.png" alt="Acme Coffee">', false)
            // A brand that was chosen is shown as chosen, also to readers in dark mode.
            ->assertDontSee('prefers-color-scheme', false);

        $subscriber = Subscriber::factory()->create();
        $this->get(route('unsubscribe', $subscriber))->assertOk()->assertSee('--accent: #b45309;', false);
        $this->get($subscriber->preferencesUrl())->assertOk()->assertSee('acme-logo.png', false);
    }

    public function test_an_untouched_brand_kit_writes_the_name_and_follows_dark_mode(): void
    {
        Settings::set('organisation.name', 'Acme Coffee');

        $this->get('/subscribe')->assertOk()
            ->assertSee('<div class="brand">Acme Coffee</div>', false)
            ->assertSee('--accent: '.BrandKit::DEFAULTS['accent'].';', false)
            ->assertSee('prefers-color-scheme: dark', false)
            ->assertDontSee('class="logo"', false);
    }

    public function test_a_dark_brand_kit_gives_dark_pages_with_light_text_on_buttons_that_need_it(): void
    {
        Settings::set('brand', ['accent' => '#fde047', 'background' => '#0b1120', 'surface' => '#111827', 'text' => '#e5e7eb'] + BrandKit::DEFAULTS);

        $this->get('/subscribe')->assertOk()
            ->assertSee('color-scheme: dark;', false)
            ->assertSee('--accent-text: #111827;', false)
            ->assertSee('--on-bg: #ffffff;', false);
    }

    public function test_the_emails_of_the_public_pages_wear_the_brand_kit_too(): void
    {
        Settings::set('brand', self::BRAND);
        Settings::set('organisation.name', 'Acme Coffee');
        $subscriber = Subscriber::factory()->create(['confirmation_token' => str_repeat('b', 64)]);

        foreach ([new SubscriptionConfirmation($subscriber), new PreferencesLink($subscriber)] as $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('background-color:#b45309;color:#ffffff;', $html, 'the button is in the primary colour');
            $this->assertStringContainsString('<img src="https://cdn.example.com/acme-logo.png" alt="Acme Coffee"', $html);
            $this->assertStringContainsString('bgcolor="#f5efe6"', $html);
            $this->assertStringContainsString('Georgia', $html);
        }

        $this->assertStringContainsString('/subscribe/confirm/'.str_repeat('b', 64), (new SubscriptionConfirmation($subscriber))->render());
    }

    public function test_the_brand_kit_page_previews_the_public_pages_before_saving(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/brand/preview', ['show' => 'page', 'accent' => '#16a34a', 'radius' => 20] + BrandKit::DEFAULTS)->assertOk()
            ->assertSee('--accent: #16a34a;', false)
            ->assertSee('--radius: 20px;', false)
            ->assertSee('name="email"', false)
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline'");

        // Nothing was saved, and the next page is drawn with the stored kit again.
        $this->assertSame(BrandKit::DEFAULTS['accent'], BrandKit::get()['accent']);
        $this->get('/subscribe')->assertSee('--accent: '.BrandKit::DEFAULTS['accent'].';', false);

        $this->actingAs(User::factory()->editor()->create())->postJson('/brand/preview', ['show' => 'page'] + BrandKit::DEFAULTS)->assertForbidden();
    }

    public function test_a_stored_kit_that_is_not_what_it_should_be_falls_back_to_the_defaults(): void
    {
        Settings::set('brand', ['accent' => 'red;} body{display:none}', 'surface' => '#FFFDF8', 'font' => 'comic', 'radius' => 900, 'logo_url' => 'javascript:alert(1)', 'extra' => 'x']);

        // Compared whatever the order: MySQL hands the keys of a JSON column back sorted its own way.
        $this->assertEquals(['accent' => '#2563eb', 'surface' => '#fffdf8', 'font' => 'system', 'radius' => 32, 'logo_url' => ''], array_intersect_key(BrandKit::get(), array_flip(['accent', 'surface', 'font', 'radius', 'logo_url'])));
        $this->assertArrayNotHasKey('extra', BrandKit::get());
        $this->get('/subscribe')->assertOk()->assertDontSee('display:none', false)->assertDontSee('javascript:', false);
    }

    public function test_the_brand_kit_has_a_second_colour_that_older_kits_take_from_the_defaults(): void
    {
        Settings::set('brand', ['accent' => '#b45309', 'text' => '#292524', 'background' => '#f5efe6', 'surface' => '#ffffff', 'font' => 'system', 'radius' => 10, 'logo_url' => '']);
        $this->assertSame('#0f172a', BrandKit::get()['secondary']);

        $this->assertSame('#0f172a', BrandKit::validate(['accent' => '#B45309', 'text' => '#292524', 'background' => '#f5efe6', 'surface' => '#ffffff', 'font' => 'system', 'radius' => 10])['secondary']);
        $this->assertSame('#fde68a', BrandKit::validate(['secondary' => '#FDE68A'] + BrandKit::DEFAULTS)['secondary']);
        $this->assertSame('#808080', BrandKit::mix('#ffffff', '#000000', 0.5));
        $this->assertSame('#e6e6e6', BrandKit::mix('#000000', '#ffffff', 0.1));
    }
}

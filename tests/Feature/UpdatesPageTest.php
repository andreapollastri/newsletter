<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\User;
use App\Updates\Updater;
use App\Updates\UpdateState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UpdatesPageTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        // a git checkout of its own, so the page sees an installation it can update
        $this->tmp = sys_get_temp_dir().'/updates-page-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp.'/app/.git');
        file_put_contents($this->tmp.'/app/VERSION', "1.0.0\n");

        config(['updates.enabled' => true, 'updates.repository' => $this->tmp.'/missing']);
        $this->app->instance(Updater::class, new Updater(new UpdateState($this->tmp.'/state.json'), $this->tmp.'/app'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    public function test_only_administrators_see_the_updates_page(): void
    {
        $this->actingAs(User::factory()->manager()->create())->get('/updates')->assertForbidden();
        $this->actingAs(User::factory()->editor()->create())->get('/updates')->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->get('/updates')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('updates/index')
                ->where('version', '1.0.0')
                ->where('channel', 'stable')
                ->where('managed', true)
                ->where('schedulerRunning', false)
                ->where('busy', false));
    }

    public function test_an_administrator_asks_for_an_update_the_scheduler_starts(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);

        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('busy', false));

        $this->post('/updates/apply', ['force' => true])->assertRedirect()->assertSessionHas('success', 'The update starts within a minute…');

        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('busy', true)->where('running', false));
        $this->getJson('/updates/status')->assertOk()->assertJson(['busy' => true, 'running' => false]);

        // Asking again while one is under way changes nothing.
        $this->post('/updates/apply', ['force' => true])->assertSessionHas('error');

        $state = app(Updater::class)->state();
        $this->assertTrue($state['requested']['force']);
        $this->assertSame($admin->email, $state['requested']['by']);
        $this->assertSame(1, Activity::query()->where('event', 'updates.requested')->count());
    }

    public function test_an_administrator_chooses_the_channel_and_the_nightly_update(): void
    {
        $this->actingAs(User::factory()->create());

        $this->put('/updates/channel', ['channel' => 'beta'])->assertSessionHas('success', 'Newsletter now follows the main branch.');
        $this->put('/updates/automatic', ['automatic' => false])->assertSessionHas('success', 'Automatic updates are off.');
        $this->put('/updates/channel', ['channel' => 'nightly'])->assertSessionHasErrors('channel');

        $updater = app(Updater::class);
        $this->assertSame('beta', $updater->channel());
        $this->assertFalse($updater->automatic());
        $this->assertSame('unreachable', $updater->state()['waiting_reason']);

        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('channel', 'beta')->where('automatic', false));
    }

    public function test_an_installation_the_updater_cannot_update_says_so(): void
    {
        config(['updates.enabled' => false]);
        $this->actingAs(User::factory()->create());

        $this->get('/updates')->assertInertia(fn (Assert $page) => $page->where('enabled', false)->where('managed', false));
        $this->post('/updates/apply', ['force' => true])->assertSessionHas('error');
        $this->assertArrayNotHasKey('requested', app(Updater::class)->state());
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AssetBuild;
use App\Updates\Updater;
use App\Updates\UpdateState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * An installation of its own, with a build of the interface that says what it was built from,
 * and an npm that notes what it was asked to do.
 */
class AssetBuildTest extends TestCase
{
    use RefreshDatabase;

    private const string COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/asset-build-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->tmp.'/public/build');
        file_put_contents($this->tmp.'/VERSION', "3.5.0\n");
        file_put_contents($this->tmp.'/package-lock.json', '{}');
        file_put_contents($this->tmp.'/.app-commit', self::COMMIT."\n");
        file_put_contents($this->tmp.'/npm', "#!/bin/sh\necho \"\$*\" >> '{$this->tmp}/npm.log'\n[ -f '{$this->tmp}/npm.fail' ] && exit 1\nexit 0\n");
        chmod($this->tmp.'/npm', 0755);

        config(['updates.npm' => $this->tmp.'/npm', 'updates.assets' => true]);
        $this->app->instance(AssetBuild::class, new AssetBuild($this->tmp));
        $this->app->instance(Updater::class, new Updater(new UpdateState($this->tmp.'/state.json'), $this->tmp));
    }

    protected function tearDown(): void
    {
        putenv('NEWSLETTER_SKIP_ASSETS');
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    public function test_a_build_from_other_code_is_outdated(): void
    {
        $build = new AssetBuild($this->tmp);

        $this->assertFalse($build->isOutdated(), 'no build yet: nothing to build again');

        $this->built(version: null);
        $this->assertTrue($build->isOutdated(), 'built before builds said what they came from');

        $this->built('3.4.0');
        $this->assertTrue($build->isOutdated(self::COMMIT));

        $this->built('3.5.0', self::COMMIT);
        $this->assertFalse($build->isOutdated(self::COMMIT));
        $this->assertTrue($build->isOutdated('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'), 'same version, another commit (main)');
        $this->assertFalse($build->isOutdated(null), 'the commit counts only when both sides know it');

        file_put_contents($this->tmp.'/public/hot', 'http://localhost:5173');
        $this->assertFalse($build->isOutdated('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'), 'the dev server answers');
    }

    public function test_the_check_fails_for_a_missing_or_outdated_build(): void
    {
        $this->artisan('newsletter:assets --check')->assertFailed();

        $this->built('3.4.0');
        $this->artisan('newsletter:assets --check')
            ->expectsOutputToContain('built from 3.4.0')
            ->assertFailed();

        $this->built('3.5.0', self::COMMIT);
        $this->artisan('newsletter:assets --check')->assertSuccessful();
        $this->assertFileDoesNotExist($this->tmp.'/npm.log');
    }

    public function test_composer_install_builds_an_outdated_interface_again(): void
    {
        $this->built('3.4.0');

        $this->artisan('newsletter:assets --if-outdated')->assertSuccessful();

        $this->assertSame(['ci --no-audit --no-fund', 'run build'], $this->npm());
    }

    public function test_composer_install_builds_when_there_is_no_interface_yet(): void
    {
        $this->artisan('newsletter:assets --if-outdated')
            ->expectsOutputToContain('There is no build of the interface yet.')
            ->assertSuccessful();

        $this->assertSame(['ci --no-audit --no-fund', 'run build'], $this->npm());
    }

    public function test_composer_install_leaves_a_current_build_alone(): void
    {
        $this->built('3.5.0', self::COMMIT);

        $this->artisan('newsletter:assets --if-outdated')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmp.'/npm.log');
    }

    public function test_composer_install_leaves_the_dev_server_alone(): void
    {
        file_put_contents($this->tmp.'/public/hot', 'http://localhost:5173');

        $this->artisan('newsletter:assets --if-outdated')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmp.'/npm.log');
    }

    public function test_composer_install_leaves_the_build_to_the_updater(): void
    {
        $this->built('3.4.0');
        putenv('NEWSLETTER_SKIP_ASSETS=1');

        $this->artisan('newsletter:assets --if-outdated')->assertSuccessful();

        $this->assertFileDoesNotExist($this->tmp.'/npm.log');
    }

    public function test_a_failed_first_build_never_stops_composer_install(): void
    {
        touch($this->tmp.'/npm.fail');

        $this->artisan('newsletter:assets --if-outdated')
            ->expectsOutputToContain('npm ci --no-audit failed')
            ->expectsOutputToContain('will fail until')
            ->assertSuccessful();
    }

    public function test_a_failed_build_never_stops_composer_install_but_fails_the_command(): void
    {
        $this->built('3.4.0');
        touch($this->tmp.'/npm.fail');

        $this->artisan('newsletter:assets --if-outdated')
            ->expectsOutputToContain('npm ci --no-audit failed')
            ->assertSuccessful();

        $this->artisan('newsletter:assets')->assertFailed();
    }

    public function test_administrators_are_told_when_the_interface_is_older_than_the_application(): void
    {
        $this->built('3.4.0');
        $notice = 'This interface was built for Newsletter 3.4.0, but the application is 3.5.0';

        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertSee($notice);
        $this->actingAs(User::factory()->manager()->create())->get('/')->assertOk()->assertDontSee($notice);

        $this->built('3.5.0', self::COMMIT);
        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertDontSee('data-outdated-interface', false);
    }

    /** A build of the interface, saying what it was built from (nothing, with no version). */
    private function built(?string $version, ?string $commit = null): void
    {
        file_put_contents($this->tmp.'/public/build/manifest.json', '{}');
        @unlink($this->tmp.'/'.AssetBuild::STAMP);

        if ($version !== null) {
            file_put_contents($this->tmp.'/'.AssetBuild::STAMP, json_encode(['version' => $version, 'commit' => $commit]));
        }
    }

    /** @return list<string> */
    private function npm(): array
    {
        return file($this->tmp.'/npm.log', FILE_IGNORE_NEW_LINES) ?: [];
    }
}

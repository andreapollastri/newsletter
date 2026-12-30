<?php

namespace App\Console\Commands\Newsletter;

use App\Support\AssetBuild;
use App\Updates\Updater;
use Illuminate\Console\Command;

class BuildAssets extends Command
{
    protected $signature = 'newsletter:assets
        {--check : Only say whether the interface was built from this code (exit 1 when it was not)}
        {--if-outdated : Build when there is no interface yet or it was built from another version or commit, and never fail: composer install runs it}';

    protected $description = 'Build the interface (npm ci, npm run build), or check that it was built from this code';

    public function handle(AssetBuild $build, Updater $updater): int
    {
        $commit = $updater->installedCommit();

        if ($this->option('check')) {
            return $this->check($build, $commit);
        }

        if ($this->option('if-outdated')) {
            return $this->buildIfOutdated($build, $commit);
        }

        $this->components->info('Building the interface');

        return $this->build($build) ? self::SUCCESS : self::FAILURE;
    }

    private function check(AssetBuild $build, ?string $commit): int
    {
        $line = $build->describe($commit);

        if ($build->hot()) {
            $this->components->info($line);

            return self::SUCCESS;
        }

        if (! $build->exists() || $build->isOutdated($commit)) {
            $this->components->error($line.' Run php artisan newsletter:assets.');

            return self::FAILURE;
        }

        $this->components->info($line);

        return self::SUCCESS;
    }

    /**
     * After composer install: an update that changed the code without building the interface
     * would keep serving the old one, and a Cipi or Deployer release that skipped npm would go
     * live with no public/build at all (every page that uses Vite then returns 500). The updater
     * builds right after composer install, and tells this to stay out of it (NEWSLETTER_SKIP_ASSETS).
     */
    private function buildIfOutdated(AssetBuild $build, ?string $commit): int
    {
        if (filter_var(getenv('NEWSLETTER_SKIP_ASSETS'), FILTER_VALIDATE_BOOL)) {
            return self::SUCCESS;
        }

        if (! config('updates.assets', true)) {
            $this->components->info('The interface is not built here (APP_UPDATE_ASSETS is off).');

            return self::SUCCESS;
        }

        if ($build->hot() || ($build->exists() && ! $build->isOutdated($commit))) {
            $this->components->info($build->describe($commit));

            return self::SUCCESS;
        }

        $again = $build->exists();

        $this->components->warn($build->describe($commit).($again ? ' Building it again.' : ' Building it.'));

        if (! $this->build($build)) {
            $this->components->warn($again
                ? 'The previous interface stays until php artisan newsletter:assets succeeds.'
                : 'The pages that use the interface will fail until php artisan newsletter:assets succeeds.');
        }

        return self::SUCCESS;
    }

    private function build(AssetBuild $build): bool
    {
        $failure = $build->build(fn (string $output) => $this->output->write($output));

        if ($failure !== null) {
            $this->components->error($failure);

            return false;
        }

        $this->components->info('The interface is built ('.$build->version().').');

        return true;
    }
}

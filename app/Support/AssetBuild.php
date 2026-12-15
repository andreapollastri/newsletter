<?php

namespace App\Support;

use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The interface (React, built by Vite into public/build) next to the code it runs with.
 *
 * `npm run build` writes public/build/build.json with the VERSION and the commit it was built
 * from. An update that skips the build leaves the previous interface in place, and the pages
 * and options of the new version are simply not there: this tells the two apart, and builds
 * the interface again.
 */
final class AssetBuild
{
    /** What Vite writes next to its manifest (see vite.config.js). */
    public const string STAMP = 'public/build/build.json';

    private string $base;

    public function __construct(?string $base = null)
    {
        $base ??= base_path();
        $this->base = rtrim($base, '/');
    }

    /** The Vite dev server answers instead of the build (public/hot). */
    public function hot(): bool
    {
        return is_file($this->base.'/public/hot');
    }

    /** There is a build at all. */
    public function exists(): bool
    {
        return is_file($this->base.'/public/build/manifest.json');
    }

    /** The VERSION of the code. */
    public function version(): string
    {
        return trim((string) @file_get_contents($this->base.'/VERSION')) ?: 'dev';
    }

    /**
     * What the build says it was made from; null for a build made before it said so.
     *
     * @return array{version: string|null, commit: string|null}|null
     */
    public function builtFrom(): ?array
    {
        $stamp = json_decode((string) @file_get_contents($this->base.'/'.self::STAMP), true);

        if (! is_array($stamp)) {
            return null;
        }

        return [
            'version' => is_string($stamp['version'] ?? null) ? $stamp['version'] : null,
            'commit' => is_string($stamp['commit'] ?? null) ? $stamp['commit'] : null,
        ];
    }

    /**
     * The build was made from other code: another version, or another commit when both are
     * known. Nothing is outdated while the dev server answers, nor when there is no build.
     */
    public function isOutdated(?string $commit = null): bool
    {
        if ($this->hot() || ! $this->exists()) {
            return false;
        }

        $built = $this->builtFrom();

        if ($built === null || $built['version'] !== $this->version()) {
            return true;
        }

        return $commit !== null && $built['commit'] !== null && $built['commit'] !== $commit;
    }

    /** The build against the code, in a line for the console. */
    public function describe(?string $commit = null): string
    {
        $built = $this->builtFrom();
        $code = $this->label($this->version(), $commit);

        return match (true) {
            $this->hot() => 'The Vite dev server is running (public/hot): the interface comes from it.',
            ! $this->exists() => 'There is no build of the interface yet.',
            $built === null => "The interface was built by a version older than the code ({$code}).",
            $this->isOutdated($commit) => 'The interface was built from '.$this->label($built['version'], $built['commit'])." and the code is {$code}.",
            default => "The interface was built from {$code}, like the code.",
        };
    }

    /** For an administrator, in the page: the interface is older than the application. */
    public function notice(): ?string
    {
        if (! $this->isOutdated()) {
            return null;
        }

        $built = $this->builtFrom()['version'] ?? null;
        $command = 'php artisan newsletter:assets';

        return $built === null
            ? __('This interface was built for an earlier version of Newsletter than :version: some screens and options may be missing. On the server, run :command.', ['version' => $this->version(), 'command' => $command])
            : __('This interface was built for Newsletter :built, but the application is :version: some screens and options may be missing. On the server, run :command.', ['built' => $built, 'version' => $this->version(), 'command' => $command]);
    }

    /**
     * npm ci (npm install without a lockfile) and npm run build — on a release of Cipi, its own
     * build script, with the Node it chose for the application, as the updater does.
     *
     * @param  callable(string): void  $output
     * @return string|null why it failed; null when it was built
     */
    public function build(callable $output): ?string
    {
        $nodeBuild = dirname($this->base, 2).'/.deployer/node-build.sh';

        if (basename(dirname($this->base)) === 'releases' && is_executable($nodeBuild)) {
            return $this->run([$nodeBuild, $this->base], $output);
        }

        $npm = (string) (config('updates.npm') ?: (new ExecutableFinder)->find('npm'));

        if ($npm === '') {
            return 'npm is not on the PATH: install Node.js 22 or newer, or set APP_UPDATE_NPM to its path.';
        }

        $install = is_file($this->base.'/package-lock.json') ? 'ci' : 'install';

        return $this->run([$npm, $install, '--no-audit', '--no-fund'], $output)
            ?? $this->run([$npm, 'run', 'build'], $output);
    }

    /**
     * @param  list<string>  $command
     * @param  callable(string): void  $output
     */
    private function run(array $command, callable $output): ?string
    {
        $result = Process::path($this->base)->timeout(1800)
            ->run($command, fn (string $type, string $buffer) => $output($buffer));

        if ($result->successful()) {
            return null;
        }

        $step = implode(' ', array_map(fn (string $part) => str_starts_with($part, '/') ? basename($part) : $part, array_slice($command, 0, 3)));

        return "{$step} failed (exit {$result->exitCode()}).";
    }

    private function label(?string $version, ?string $commit): string
    {
        return ($version ?? 'an unknown version').($commit !== null ? ' ('.substr($commit, 0, 7).')' : '');
    }
}

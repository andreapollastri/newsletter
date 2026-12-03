<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The updater installs a release tag only when the VERSION file of that build says the same version:
 * a tag cut while the file says something else can never be installed.
 */
class ReleaseVersionTest extends TestCase
{
    public function test_the_version_file_says_the_newest_release_of_the_changelog(): void
    {
        $root = dirname(__DIR__, 2);
        $version = trim((string) file_get_contents($root.'/VERSION'));

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version, 'VERSION is a plain release number: a tag is refused when it does not match it');
        $this->assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', (string) file_get_contents($root.'/CHANGELOG.md'), $newest));
        $this->assertSame($newest[1], $version, 'VERSION and the newest entry of CHANGELOG.md name the same release');
    }
}

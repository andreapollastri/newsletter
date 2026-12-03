<?php

namespace Tests;

use App\Support\Settings;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pages are asserted through Inertia: the compiled assets are not needed.
        $this->withoutVite();

        Settings::flush();
    }
}

<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * Runs before RefreshDatabase (a trait set up here), so a misconfigured
     * run is refused before anything can be wiped.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        if ($this->app->configurationIsCached()) {
            throw new RuntimeException('Refusing to run tests with cached config; run php artisan config:clear.');
        }

        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException("Refusing to run tests against non-testing database [{$database}].");
        }

        return parent::setUpTraits();
    }
}

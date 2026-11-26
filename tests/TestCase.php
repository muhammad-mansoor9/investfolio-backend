<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Some tests write (inside transactions): never let them reach the database configured in .env.
        if (! str_ends_with((string) config('database.connections.'.config('database.default').'.database'), '_test')) {
            $this->fail('Tests run only against a *_test database: see phpunit.xml.');
        }
    }
}

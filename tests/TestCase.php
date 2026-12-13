<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Integration\MariaDbConcurrencyTest;

abstract class TestCase extends BaseTestCase
{
    final public function createApplication(): Application
    {
        $app = parent::createApplication();

        // setUp() after parent::setUp() would be too late. RefreshDatabase
        // runs migrations and opens transactions as part of that call.
        TestEnvironment::verify($app, static::class === MariaDbConcurrencyTest::class);

        return $app;
    }
}

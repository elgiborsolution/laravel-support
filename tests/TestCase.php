<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ElgiborSolution\Support\Tests\Fakes\FakeTenancy;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function tearDown(): void
    {
        FakeTenancy::initialize(null);
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class];
    }
}

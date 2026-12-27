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
        (new \ReflectionProperty(\ElgiborSolution\Support\Config\LegacyConfig::class, 'installCommands'))->setValue(null, []);
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class];
    }

    /** SUPPORT_TEST_DATABASE (+ _DRIVER/_HOST/_PORT/_USER/_PASSWORD): run on a real MySQL / PostgreSQL (CI concurrency job). */
    protected function defineEnvironment($app): void
    {
        $database = getenv('SUPPORT_TEST_DATABASE');
        if ($database === false || $database === '') {
            return; // testbench default: sqlite :memory:
        }
        if (! preg_match('/^support_test_[a-z0-9_]+$/', $database)) {
            throw new \RuntimeException('Real-database tests require an isolated support_test_* database.');
        }
        $pgsql = getenv('SUPPORT_TEST_DRIVER') === 'pgsql';
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => $pgsql ? 'pgsql' : 'mysql',
            'host' => getenv('SUPPORT_TEST_HOST') ?: '127.0.0.1',
            'port' => getenv('SUPPORT_TEST_PORT') ?: ($pgsql ? '5432' : '3306'),
            'database' => $database,
            'username' => getenv('SUPPORT_TEST_USER') ?: 'root',
            'password' => getenv('SUPPORT_TEST_PASSWORD') ?: '',
            'prefix' => '',
        ] + ($pgsql
            ? ['charset' => 'utf8', 'search_path' => 'public', 'sslmode' => 'disable']
            : ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true]));
    }
}

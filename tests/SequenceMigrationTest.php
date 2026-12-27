<?php

namespace ElgiborSolution\Support\Tests;

use Orchestra\Testbench\Attributes\DefineEnvironment;

class SequenceMigrationTest extends TestCase
{
    private function loaded(): bool
    {
        return in_array(realpath(__DIR__.'/../database/migrations'), array_map('realpath', $this->app['migrator']->paths()), true);
    }

    public function test_the_provider_loads_the_migration_by_default(): void
    {
        $this->assertTrue($this->loaded());
    }

    #[DefineEnvironment('withoutMigrations')]
    public function test_loading_can_be_switched_off(): void
    {
        $this->assertFalse($this->loaded());
    }

    protected function withoutMigrations($app): void
    {
        $app['config']->set('elgibor.numbering.migrations', false);
    }
}

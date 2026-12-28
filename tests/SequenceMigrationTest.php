<?php

namespace ElgiborSolution\Support\Tests;

use Orchestra\Testbench\Attributes\DefineEnvironment;

/** The provider loads each support migration unless its switch is off (numbering.migrations / lifecycle.migrations). */
class SequenceMigrationTest extends TestCase
{
    private function loaded(string $table): bool
    {
        $file = realpath(glob(__DIR__."/../database/migrations/*_create_{$table}_table.php")[0]);

        return in_array($file, array_map('realpath', $this->app['migrator']->paths()), true);
    }

    public function test_the_provider_loads_both_migrations_by_default(): void
    {
        $this->assertTrue($this->loaded('elgibor_sequences'));
        $this->assertTrue($this->loaded('elgibor_lifecycle_history'));
    }

    #[DefineEnvironment('withoutNumberingMigrations')]
    public function test_numbering_loading_can_be_switched_off(): void
    {
        $this->assertFalse($this->loaded('elgibor_sequences'));
        $this->assertTrue($this->loaded('elgibor_lifecycle_history'));
    }

    #[DefineEnvironment('withoutLifecycleMigrations')]
    public function test_lifecycle_loading_can_be_switched_off(): void
    {
        $this->assertTrue($this->loaded('elgibor_sequences'));
        $this->assertFalse($this->loaded('elgibor_lifecycle_history'));
    }

    protected function withoutNumberingMigrations($app): void
    {
        $app['config']->set('elgibor.numbering.migrations', false);
    }

    protected function withoutLifecycleMigrations($app): void
    {
        $app['config']->set('elgibor.lifecycle.migrations', false);
    }
}

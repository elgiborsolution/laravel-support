<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Console\InstallsPackage;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

class InstallAndLegacyConfigTest extends TestCase
{
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->target = config_path('demo-install.php');
        File::delete($this->target);
        $source = sys_get_temp_dir().'/demo-install-source.php';
        file_put_contents($source, "<?php return ['v' => 1];\n");
        ServiceProvider::$publishGroups['demo-config'] = [$source => $this->target];
        ServiceProvider::$publishes[self::class] = [$source => $this->target];

        config(['demo.permissions' => ['view' => 'Demo.Items.View', 'nested' => ['edit' => 'Demo.Items.Edit'], 'off' => null]]);

        $this->app->make(Kernel::class)->registerCommand(new class extends Command
        {
            use InstallsPackage;

            protected $signature = 'demo:install {--force}';

            public function handle(): int
            {
                $this->publishTags(['demo-config']);
                $this->permissionsHint('demo');
                $this->nextSteps(['php artisan migrate']);

                return self::SUCCESS;
            }
        });
    }

    protected function tearDown(): void
    {
        File::delete($this->target);
        parent::tearDown();
    }

    public function test_install_is_idempotent_and_prints_hints(): void
    {
        $this->artisan('demo:install')
            ->expectsOutputToContain('Demo.Items.View, Demo.Items.Edit')
            ->expectsOutputToContain('1. php artisan migrate')
            ->assertSuccessful();
        $this->assertFileExists($this->target);

        file_put_contents($this->target, "<?php return ['v' => 'edited'];\n");
        $this->artisan('demo:install')->assertSuccessful();
        $this->assertStringContainsString('edited', (string) file_get_contents($this->target), 'rerun keeps app edits');

        $this->artisan('demo:install', ['--force' => true])->assertSuccessful();
        $this->assertStringNotContainsString('edited', (string) file_get_contents($this->target));
    }

    private function runningInConsole(bool $value): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setValue($this->app, $value);
    }

    public function test_published_migration_detection(): void
    {
        $command = new class extends Command
        {
            use InstallsPackage;

            public function exists(string $suffix): bool
            {
                return $this->publishedMigrationExists($suffix);
            }
        };
        File::ensureDirectoryExists(database_path('migrations'));
        $file = database_path('migrations/2026_12_26_000000_create_demo_items_table.php');
        File::delete($file);

        $this->assertFalse($command->exists('_create_demo_items_table.php'));
        File::put($file, '<?php');
        $this->assertTrue($command->exists('_create_demo_items_table.php'));
        File::delete($file);
    }

    public function test_only_changed_or_removed_values_count(): void
    {
        config(['demo.routes' => ['prefix' => 'api/demo'], 'demo.tenancy' => ['header' => 'X-Tenant'], 'demo.old_flag' => null]);

        LegacyConfig::assertAbsent('elgibor-solution/demo', 'demo', [
            'old_flag' => 'removed',                               // null: absent
            'tenancy.header' => ['use elgibor.tenancy.header', 'X-Tenant'], // still the old default
            'missing' => 'removed',
        ], ['DEMO_OLD' => 'removed']);
        $this->addToAssertionCount(1);
    }

    public function test_http_requests_fail_loudly(): void
    {
        config(['demo.tenancy.header' => 'X-Org', 'demo.removed_env' => ['DEMO_OLD' => true]]);
        $this->runningInConsole(false);

        try {
            LegacyConfig::assertAbsent('elgibor-solution/demo', 'demo', ['tenancy.header' => ['use elgibor.tenancy.header', 'X-Tenant']], ['DEMO_OLD' => 'use ELGIBOR_X']);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('- config demo.tenancy.header: use elgibor.tenancy.header', $e->getMessage());
            $this->assertStringContainsString('- env DEMO_OLD: use ELGIBOR_X', $e->getMessage());
        } finally {
            $this->runningInConsole(true);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function maintenanceCommands(): array
    {
        return ['vendor:publish' => ['vendor:publish'], 'package:discover' => ['package:discover'], 'own declared install' => ['loki:install'], 'bare artisan' => ['']];
    }

    #[DataProvider('maintenanceCommands')]
    public function test_maintenance_commands_only_warn(string $command): void
    {
        config(['l3' => ['loki' => []]]);
        LegacyConfig::installCommand('l3', 'loki:install');
        Log::spy();

        $this->withArgv($command, fn () => LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', ['' => 'rename config/l3.php to config/loki.php']));
        Log::shouldHaveReceived('warning')->once();
    }

    /** @return array<string, array{0: string}> */
    public static function failingCommands(): array
    {
        // route:cache/optimize would cache a route table without the package routes; scheduled package commands and workers run stale config.
        return ['route:cache' => ['route:cache'], 'optimize' => ['optimize'], 'config:cache' => ['config:cache'], 'scheduled package command' => ['demo:prune'], 'queue worker' => ['queue:work'], 'migrate' => ['migrate'],
            // only the package's OWN install command warns: a third-party or another package's install runs with this stale config
            'third-party install' => ['passport:install'], 'other package install' => ['demo:install']];
    }

    #[DataProvider('failingCommands')]
    public function test_other_console_commands_throw(string $command): void
    {
        config(['l3' => ['loki' => []]]);
        LegacyConfig::installCommand('l3', 'loki:install');
        LegacyConfig::installCommand('demo', 'demo:install');

        $this->expectException(LegacyConfigException::class);
        $this->expectExceptionMessage('- config l3: rename config/l3.php to config/loki.php');
        $this->withArgv($command, fn () => LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', ['' => 'rename config/l3.php to config/loki.php']));
    }

    public function test_undeclared_packages_get_no_install_exception(): void
    {
        config(['l3' => ['loki' => []]]);

        $this->expectException(LegacyConfigException::class);
        $this->withArgv('loki:install', fn () => LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', ['' => 'rename config/l3.php to config/loki.php']));
    }

    private function withArgv(string $command, \Closure $callback): void
    {
        $saved = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = $command === '' ? ['artisan'] : ['artisan', $command, '--no-interaction'];
        try {
            $callback();
        } finally {
            $_SERVER['argv'] = $saved;
        }
    }

    public function test_env_records_only_names(): void
    {
        putenv('DEMO_SET=secret');
        try {
            $this->assertSame(['DEMO_SET' => true], LegacyConfig::env(['DEMO_SET', 'DEMO_UNSET']));
        } finally {
            putenv('DEMO_SET');
        }
    }
}

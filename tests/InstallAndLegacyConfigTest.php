<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Console\InstallsPackage;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;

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

    public function test_console_only_warns_and_queue_jobs_are_refused(): void
    {
        config(['l3' => ['loki' => []]]);
        Log::spy();

        LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', ['' => 'rename config/l3.php to config/loki.php']);
        Log::shouldHaveReceived('warning')->once();

        $this->expectException(LegacyConfigException::class);
        $this->expectExceptionMessage('- config l3: rename config/l3.php to config/loki.php');
        Event::dispatch(new JobProcessing('sync', $this->createStub(Job::class)));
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

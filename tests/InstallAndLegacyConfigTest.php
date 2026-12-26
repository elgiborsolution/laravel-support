<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Console\InstallsPackage;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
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

    public function test_legacy_keys_fail_loudly(): void
    {
        config(['l3' => ['loki' => []]]);

        LegacyConfig::assertAbsent('demo', ['laravelDatabaseEncryption' => 'use config/database-encryption.php']);

        $this->expectException(LegacyConfigException::class);
        $this->expectExceptionMessage('- l3: rename config/l3.php to config/loki.php');
        LegacyConfig::assertAbsent('demo', ['l3' => 'rename config/l3.php to config/loki.php']);
    }
}

<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class PackageRoutesTest extends TestCase
{
    private function routes(): array
    {
        Route::getRoutes()->refreshNameLookups();

        return collect(Route::getRoutes()->getRoutes())->keyBy(fn ($r) => $r->uri())->all();
    }

    public function test_api_and_webhook_groups_follow_the_standard_config(): void
    {
        config(['pay.routes' => [
            'enabled' => true,
            'prefix' => '/api/pay/',
            'middleware' => ['api', 'auth:api'],
            'webhook_middleware' => ['api'],
        ]]);

        PackageRoutes::api('pay', fn () => Route::get('bills', fn () => 'ok'));
        PackageRoutes::webhooks('pay', fn () => Route::post('callback', fn () => 'ok'));

        $routes = $this->routes();
        $this->assertSame(['api', 'auth:api'], $routes['api/pay/bills']->gatherMiddleware());
        $this->assertSame('pay', $routes['api/pay/bills']->getAction(PackageRoutes::ACTION));
        $this->assertSame(['api'], $routes['api/pay/callback']->gatherMiddleware());
        $this->assertNull($routes['api/pay/callback']->getAction(PackageRoutes::ACTION), 'webhooks keep provider formats');
    }

    public function test_defaults_are_secure_and_attributes_override(): void
    {
        config(['flow.routes' => ['prefix' => 'api/approval', 'admin_prefix' => 'api/approval-admin']]);

        PackageRoutes::api('flow', fn () => Route::get('pending', fn () => 'ok'));
        PackageRoutes::api('flow', fn () => Route::get('settings', fn () => 'ok'), [
            'prefix' => config('flow.routes.admin_prefix'),
            'middleware' => ['api', 'auth:api', 'can:Approval.Settings.View'],
        ]);
        PackageRoutes::webhooks('flow', fn () => Route::post('hook', fn () => 'ok'));

        $routes = $this->routes();
        $this->assertSame(['api', 'auth:api'], $routes['api/approval/pending']->gatherMiddleware());
        $this->assertSame(['api', 'auth:api', 'can:Approval.Settings.View'], $routes['api/approval-admin/settings']->gatherMiddleware());
        $this->assertSame('flow', $routes['api/approval-admin/settings']->getAction(PackageRoutes::ACTION));
        $this->assertSame(['api'], $routes['api/approval/hook']->gatherMiddleware());
    }

    public function test_disabled_registers_nothing(): void
    {
        config(['off.routes' => ['enabled' => false]]); // no prefix needed when disabled
        $before = count(Route::getRoutes()->getRoutes());

        PackageRoutes::api('off', fn () => Route::get('a', fn () => 'ok'));
        PackageRoutes::webhooks('off', fn () => Route::post('b', fn () => 'ok'));

        $this->assertCount($before, Route::getRoutes()->getRoutes());
    }

    public function test_nested_api_groups_are_refused(): void
    {
        config(['a.routes' => ['prefix' => 'a'], 'b.routes' => ['prefix' => 'b']]);

        $this->expectException(\LogicException::class);
        PackageRoutes::api('a', fn () => PackageRoutes::api('b', fn () => null));
    }

    public function test_apps_can_mark_their_own_routes(): void
    {
        Route::group(PackageRoutes::marker('app') + ['prefix' => 'api/app'], fn () => Route::get('orders', fn () => 'ok'));

        $this->assertSame('app', $this->routes()['api/app/orders']->getAction(PackageRoutes::ACTION));
    }

    public function test_missing_prefix_fails_loudly_on_http(): void
    {
        config(['old.routes' => ['api' => ['prefix' => 'api/old']]]);
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setValue($this->app, false);

        try {
            $this->expectException(LegacyConfigException::class);
            PackageRoutes::api('old', fn () => null);
        } finally {
            $console->setValue($this->app, true);
        }
    }

    public function test_missing_prefix_throws_in_route_cache(): void
    {
        config(['old.routes' => ['api' => ['prefix' => 'api/old']]]);
        $saved = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['artisan', 'route:cache'];

        try {
            $this->expectException(LegacyConfigException::class);
            PackageRoutes::api('old', fn () => null);
        } finally {
            $_SERVER['argv'] = $saved;
        }
    }

    public function test_missing_prefix_only_warns_in_maintenance_commands_and_registers_nothing(): void
    {
        config(['old.routes' => ['api' => ['prefix' => 'api/old']]]);
        Log::spy();
        $saved = $_SERVER['argv'] ?? null;
        $_SERVER['argv'] = ['artisan', 'package:discover'];

        try {
            PackageRoutes::api('old', fn () => Route::get('x', fn () => 'x'));
            PackageRoutes::webhooks('old', fn () => Route::get('y', fn () => 'y'));
        } finally {
            $_SERVER['argv'] = $saved;
        }

        Log::shouldHaveReceived('warning')->twice();
        $routes = $this->routes();
        $this->assertArrayNotHasKey('x', $routes);
        $this->assertArrayNotHasKey('y', $routes);
    }

    public function test_missing_prefix_warns_only_in_the_packages_own_install_command(): void
    {
        config(['old.routes' => ['api' => ['prefix' => 'api/old']]]);
        LegacyConfig::installCommand('old', 'old:install');
        Log::spy();
        $saved = $_SERVER['argv'] ?? null;

        try {
            $_SERVER['argv'] = ['artisan', 'old:install'];
            PackageRoutes::api('old', fn () => Route::get('x', fn () => 'x'));
            Log::shouldHaveReceived('warning')->once();

            $_SERVER['argv'] = ['artisan', 'passport:install'];
            $this->expectException(LegacyConfigException::class);
            PackageRoutes::api('old', fn () => null);
        } finally {
            $_SERVER['argv'] = $saved;
        }
    }
}

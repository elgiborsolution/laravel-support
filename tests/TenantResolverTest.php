<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Http\PackageRoutes;
use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ElgiborSolution\Support\Tests\Fakes\FakeTenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;

class TenantResolverTest extends TestCase
{
    /** Request on a package API route (marked) unless $packageRoute is false. */
    private function request(?array $user, array $headers = [], array $routeParams = [], bool $packageRoute = true): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $request = Request::create('/x', 'GET', [], [], [], $server);
        $request->setUserResolver(fn () => $user === null ? null : new GenericUser($user));

        $action = ['uses' => fn () => null] + ($packageRoute ? PackageRoutes::marker('demo') : []);
        $route = (new Route('GET', 'x/{tenantId?}', $action))->bind($request);
        foreach ($routeParams as $key => $value) {
            $route->setParameter($key, $value);
        }
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    private function resolver(): TenantResolver
    {
        return $this->app->make(TenantResolver::class);
    }

    private function denied(callable $call): void
    {
        try {
            $call();
            $this->fail('expected AuthorizationException');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_default_binding_and_user_tenant(): void
    {
        $this->assertInstanceOf(DefaultTenantResolver::class, $this->resolver());
        $this->assertSame('7', $this->resolver()->forUser(new GenericUser(['id' => 1, 'tenant_id' => 7])));
        $this->assertNull($this->resolver()->forUser(new GenericUser(['id' => 1])));
        $this->assertNull($this->resolver()->forUser(null));
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7])));
        $this->assertNull($this->resolver()->current($this->request(null)));
    }

    public function test_own_tenant_header_ok_other_tenant_denied(): void
    {
        $user = ['id' => 1, 'tenant_id' => 7];
        $this->assertSame('7', $this->resolver()->current($this->request($user, ['X-Tenant' => '7'])));
        $this->denied(fn () => $this->resolver()->current($this->request($user, ['X-Tenant' => '8'])));
        $this->denied(fn () => $this->resolver()->current($this->request(['id' => 1], ['X-Tenant' => '8'])));
    }

    public function test_header_and_route_are_ignored_outside_package_routes(): void
    {
        // e.g. a BNI callback route with {tenantId}, or a host-app route: listeners must not 403.
        $request = $this->request(null, ['X-Tenant' => '8'], ['tenantId' => '9'], packageRoute: false);

        $this->assertNull($this->resolver()->named($request));
        $this->assertNull($this->resolver()->current($request));
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8'], [], false)));
    }

    public function test_gate_decides_when_defined(): void
    {
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $user->id === 1 && $tenant === '8');

        $this->assertSame('8', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8'])));
        $this->denied(fn () => $this->resolver()->current($this->request(['id' => 2, 'tenant_id' => 8], ['X-Tenant' => '8'])));
        $this->assertFalse($this->resolver()->allows(new GenericUser(['id' => 1, 'tenant_id' => 7]), '7'), 'the gate replaces the attribute rule');
    }

    public function test_without_user_only_the_trusted_attribute_counts(): void
    {
        $this->denied(fn () => $this->resolver()->current($this->request(null, ['X-Tenant' => '8'])));

        $trusted = $this->request(null, ['X-Tenant' => '8']);
        $trusted->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, '8');
        $this->assertSame('8', $this->resolver()->current($trusted));

        $mismatch = $this->request(null, ['X-Tenant' => '9']);
        $mismatch->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, '8');
        $this->denied(fn () => $this->resolver()->current($mismatch));

        $only = $this->request(null);
        $only->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, '8');
        $this->assertSame('8', $this->resolver()->current($only));
    }

    public function test_named_requested_and_route_values(): void
    {
        $user = ['id' => 1, 'tenant_id' => 7];
        $this->assertSame('7', $this->resolver()->current($this->request($user, [], ['tenantId' => '7'])));
        $this->assertNull($this->resolver()->requested($this->request($user)), 'nothing named');
        $this->assertSame('acme', $this->resolver()->named($this->request(['id' => 1], [], ['tenantId' => 'acme'])), 'named() does not authorize');
        $this->denied(fn () => $this->resolver()->requested($this->request(['id' => 1], [], ['tenantId' => 'acme'])));
        $this->denied(fn () => $this->resolver()->named($this->request($user, ['X-Tenant' => '8'], ['tenantId' => '7'])));

        $bound = new class
        {
            public function getTenantKey(): string
            {
                return '7';
            }
        };
        $this->assertSame('7', $this->resolver()->requested($this->request($user, [], ['tenantId' => $bound])));
        $this->denied(fn () => $this->resolver()->named($this->request($user, [], ['tenantId' => new \stdClass])));
    }

    public function test_run_as_overrides_and_restores(): void
    {
        $request = $this->request(['id' => 1, 'tenant_id' => 7]);
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => new GenericUser(['id' => 1, 'tenant_id' => 7])); // auth's rebinding replaced it

        $seen = $this->resolver()->runAs('9', fn () => [
            $this->resolver()->current(),
            $this->resolver()->runAs(null, fn () => $this->resolver()->current()),
            $this->resolver()->current(),
        ]);

        $this->assertSame(['9', null, '9'], $seen);
        $this->assertSame('7', $this->resolver()->current());

        try {
            $this->resolver()->runAs('9', fn () => throw new \RuntimeException('job failed'));
        } catch (\RuntimeException) {
        }
        $this->assertSame('7', $this->resolver()->current(), 'restored after an exception');
    }

    public function test_console_ignores_the_auth_guard_user(): void
    {
        // A worker's guard keeps the last job's user; background work must name its tenant with runAs().
        $this->app['request']->setUserResolver(fn () => null);
        $this->app['auth']->guard()->setUser(new GenericUser(['id' => 1, 'tenant_id' => 7]));

        $this->assertNull($this->resolver()->current());
        $this->assertSame('9', $this->resolver()->runAs('9', fn () => $this->resolver()->current()));
    }

    public function test_initialized_stancl_tenant_is_used_and_checked(): void
    {
        FakeTenancy::initialize('9');
        $this->assertSame('9', $this->resolver()->current($this->request(['id' => 1])));
        $this->assertSame('9', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 9])));
        $this->denied(fn () => $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7])));

        config(['elgibor.tenancy.stancl' => false]);
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7])));
    }

    public function test_disabling_header_ignores_it(): void
    {
        config(['elgibor.tenancy.header' => null]);
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8'])));
    }
}

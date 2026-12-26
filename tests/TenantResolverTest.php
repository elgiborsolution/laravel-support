<?php

namespace ElgiborSolution\Support\Tests;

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
    private function request(?array $user, array $headers = [], array $routeParams = []): Request
    {
        $request = Request::create('/x', 'GET', [], [], [], array_combine(
            array_map(fn ($h) => 'HTTP_'.strtoupper(str_replace('-', '_', $h)), array_keys($headers)),
            array_values($headers),
        ) ?: []);
        $request->setUserResolver(fn () => $user === null ? null : new GenericUser($user));

        if ($routeParams !== []) {
            $route = (new Route('GET', 'x/{tenantId}', fn () => null))->bind($request);
            foreach ($routeParams as $key => $value) {
                $route->setParameter($key, $value);
            }
            $request->setRouteResolver(fn () => $route);
        }

        return $request;
    }

    private function resolver(): TenantResolver
    {
        return $this->app->make(TenantResolver::class);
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

    public function test_header_for_own_tenant_is_accepted(): void
    {
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '7'])));
    }

    public function test_header_for_another_tenant_is_rejected(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8']));
    }

    public function test_user_without_tenant_cannot_pick_one_without_the_gate(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->resolver()->current($this->request(['id' => 1], ['X-Tenant' => '8']));
    }

    public function test_gate_decides_when_defined(): void
    {
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $user->id === 1 && $tenant === '8');

        $this->assertSame('8', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8'])));

        $this->expectException(AuthorizationException::class);
        $this->resolver()->current($this->request(['id' => 2, 'tenant_id' => 8], ['X-Tenant' => '8']));
    }

    public function test_allows_checks_body_named_tenants_the_same_way(): void
    {
        $user = new GenericUser(['id' => 1, 'tenant_id' => 7]);
        $this->assertTrue($this->resolver()->allows($user, '7'));
        $this->assertFalse($this->resolver()->allows($user, '8'));

        Gate::define('elgibor.tenant-access', fn ($u, string $tenant) => $tenant === '8');
        $this->assertTrue($this->resolver()->allows($user, '8'));
        $this->assertFalse($this->resolver()->allows($user, '7'), 'the gate replaces the attribute rule');
    }

    public function test_header_without_user_needs_explicit_trust(): void
    {
        try {
            $this->resolver()->current($this->request(null, ['X-Tenant' => '8']));
            $this->fail('header without user must be rejected');
        } catch (AuthorizationException) {
        }

        config(['elgibor.tenancy.trust_header_without_user' => true]);
        $this->assertSame('8', $this->resolver()->current($this->request(null, ['X-Tenant' => '8'])));
    }

    public function test_route_parameter_names_a_tenant_and_must_match_the_header(): void
    {
        $user = ['id' => 1, 'tenant_id' => 7];
        $this->assertSame('7', $this->resolver()->current($this->request($user, [], ['tenantId' => '7'])));

        $this->expectException(AuthorizationException::class);
        $this->resolver()->current($this->request($user, ['X-Tenant' => '8'], ['tenantId' => '7']));
    }

    public function test_initialized_stancl_tenant_is_used_and_checked(): void
    {
        FakeTenancy::initialize('9');
        $this->assertSame('9', $this->resolver()->current($this->request(['id' => 1])));
        $this->assertSame('9', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 9])));

        config(['elgibor.tenancy.stancl' => false]);
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7])));

        config(['elgibor.tenancy.stancl' => true]);
        $this->expectException(AuthorizationException::class);
        $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7]));
    }

    public function test_disabling_header_ignores_it(): void
    {
        config(['elgibor.tenancy.header' => null]);
        $this->assertSame('7', $this->resolver()->current($this->request(['id' => 1, 'tenant_id' => 7], ['X-Tenant' => '8'])));
    }
}

<?php

namespace ElgiborSolution\Support\Tenancy;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Which tenant a user or request acts in. Tenant keys are strings; null = central / single-tenant.
 * Implementations must never trust a client-supplied tenant without an access check.
 */
interface TenantResolver
{
    /** The user's own tenant key (from the configured user attribute). Never reads the request. */
    public function forUser(?Authenticatable $user): ?string;

    /** May this user act in this tenant key (gate when defined, else own tenant)? */
    public function allows(Authenticatable $user, string $tenantId): bool;

    /**
     * The raw tenant identifier the request names (route parameter / header), unauthorized.
     * Read only on package routes (PackageRoutes::packageOf()). Use it when the identifier must be
     * looked up first (e.g. a stancl tenant model), then call allows() with the model's tenant key.
     *
     * @throws AuthorizationException when route and header name different tenants or the route value is unusable
     */
    public function named(Request $request): ?string;

    /**
     * The tenant the request explicitly names, after the access check; null when it names none.
     *
     * @throws AuthorizationException when the named tenant may not be accessed
     */
    public function requested(Request $request): ?string;

    /**
     * The tenant the current request (or runAs() block) acts in.
     *
     * @throws AuthorizationException when the request names a tenant the user may not access
     */
    public function current(?Request $request = null): ?string;

    /**
     * Run $callback with current() fixed to $tenant (null = central), e.g. a queued job or a schedule
     * acting for a stored tenant. Nested calls stack; the previous value is restored afterwards.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(?string $tenant, Closure $callback): mixed;
}

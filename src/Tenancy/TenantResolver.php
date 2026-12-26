<?php

namespace ElgiborSolution\Support\Tenancy;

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

    /** May this user act in this tenant (gate when defined, else own tenant)? For tenants named outside headers/routes, e.g. a body field. */
    public function allows(Authenticatable $user, string $tenantId): bool;

    /**
     * The tenant the current request acts in.
     *
     * @throws AuthorizationException when the request names a tenant the user may not access
     */
    public function current(?Request $request = null): ?string;
}

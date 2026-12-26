<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tenancy (one block for every Elgibor package)
    |--------------------------------------------------------------------------
    |
    | Packages ask ElgiborSolution\Support\Tenancy\TenantResolver which tenant
    | the current request acts in. The default resolver:
    |   1. a tenant named by the route parameter or header is used only when the
    |      authenticated user may access it: the `gate` decides when defined
    |      (Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => ...)),
    |      otherwise the user's `user_attribute` must equal it; else 403;
    |   2. else the stancl/tenancy tenant when initialized (403 if the user's own
    |      tenant differs);
    |   3. else the user's `user_attribute` (null = central / single-tenant).
    |
    */
    'tenancy' => [
        // Class implementing TenantResolver; bind your own to change the rules.
        'resolver' => ElgiborSolution\Support\Tenancy\DefaultTenantResolver::class,

        // User attribute (dot notation) holding the user's tenant key.
        'user_attribute' => env('ELGIBOR_TENANT_USER_ATTRIBUTE', 'tenant_id'),

        // Request header naming a tenant; null disables it.
        'header' => 'X-Tenant',

        // Route parameter naming a tenant (e.g. accounting's {tenantId}); null disables it.
        'route_parameter' => 'tenantId',

        // Gate that decides tenant access when defined (receives the tenant key string).
        'gate' => 'elgibor.tenant-access',

        // Accept a named tenant without an authenticated user (service-to-service behind
        // your own token check). Off: such requests get 403.
        'trust_header_without_user' => false,

        // Read the initialized stancl/tenancy tenant when the package is installed.
        'stancl' => true,
    ],

];

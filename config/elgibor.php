<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Responses
    |--------------------------------------------------------------------------
    |
    | Opt-in per app. false (default): every Elgibor package answers exactly as
    | before (legacy bodies and error rendering). true: package API routes answer
    | with the envelope {status, message, data, errors} and their exceptions are
    | rendered as the envelope (host-app routes and webhooks never change).
    |
    */
    'responses' => [
        'envelope' => (bool) env('ELGIBOR_RESPONSE_ENVELOPE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy (one block for every Elgibor package)
    |--------------------------------------------------------------------------
    |
    | Packages ask ElgiborSolution\Support\Tenancy\TenantResolver which tenant
    | the current request acts in. The default resolver:
    |   0. inside TenantResolver::runAs($tenant, ...) returns $tenant (jobs, schedules);
    |   1. a tenant named by the route parameter or header (read on package routes
    |      only) is used only when the authenticated user may access it: the `gate`
    |      decides when defined (Gate::define('elgibor.tenant-access',
    |      fn ($user, string $tenantId) => ...)), otherwise the user's
    |      `user_attribute` must equal it; else 403. Without a user it must equal
    |      the request attribute `elgibor.trusted_tenant`, which only the app's own
    |      service-auth middleware may set; else 403;
    |   2. else the trusted tenant attribute, if set;
    |   3. else the stancl/tenancy tenant when initialized (403 if the user's own
    |      tenant differs);
    |   4. else the user's `user_attribute` (null = central / single-tenant).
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

        // Read the initialized stancl/tenancy tenant when the package is installed.
        'stancl' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Numbering (ElgiborSolution\Support\Numbering\Sequence)
    |--------------------------------------------------------------------------
    |
    | migrations: the provider loads the `elgibor_sequences` migration. Set false
    | when the app publishes it (vendor:publish --tag=elgibor-migrations).
    | require_tenant: throw when no tenant is passed and TenantResolver::current()
    | is null, instead of counting in the shared '' tenant (e.g. a queued job
    | that forgot runAs() would otherwise take numbers from another series).
    |
    */
    'numbering' => [
        'migrations' => true,
        'require_tenant' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Lifecycle (ElgiborSolution\Support\Lifecycle, trait HasLifecycle)
    |--------------------------------------------------------------------------
    |
    | migrations: the provider loads the `elgibor_lifecycle_history` migration.
    | Set false when the app publishes it (vendor:publish --tag=elgibor-migrations).
    |
    */
    'lifecycle' => [
        'migrations' => true,
    ],

];

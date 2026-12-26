<?php

namespace ElgiborSolution\Support\Tenancy;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

/** Rules in config('elgibor.tenancy'); see config/elgibor.php. */
class DefaultTenantResolver implements TenantResolver
{
    public function __construct(protected Container $app)
    {
    }

    public function forUser(?Authenticatable $user): ?string
    {
        $attribute = (string) config('elgibor.tenancy.user_attribute', 'tenant_id');

        return $user === null || $attribute === '' ? null : $this->key(data_get($user, $attribute));
    }

    public function current(?Request $request = null): ?string
    {
        $request ??= $this->app->bound('request') ? $this->app->make('request') : null;
        $user = $request?->user();
        $requested = $request === null ? null : $this->requested($request);

        if ($requested !== null) {
            if ($user === null) {
                if (config('elgibor.tenancy.trust_header_without_user', false)) {
                    return $requested;
                }

                throw new AuthorizationException('A tenant was requested without an authenticated user.');
            }

            if (! $this->allows($user, $requested)) {
                throw new AuthorizationException('You do not have access to this tenant.');
            }

            return $requested;
        }

        $own = $this->forUser($user);
        $initialized = $this->stanclTenant();
        if ($initialized !== null) {
            if ($own !== null && $own !== $initialized) {
                throw new AuthorizationException('You do not have access to this tenant.');
            }

            return $initialized;
        }

        return $own;
    }

    /** Tenant named by the route parameter or header; both given and different = 403. */
    protected function requested(Request $request): ?string
    {
        $parameter = config('elgibor.tenancy.route_parameter');
        $header = config('elgibor.tenancy.header');

        $fromRoute = is_string($parameter) && $parameter !== '' && $request->route() !== null
            ? $this->key($request->route($parameter))
            : null;
        $fromHeader = is_string($header) && $header !== '' ? $this->key($request->header($header)) : null;

        if ($fromRoute !== null && $fromHeader !== null && $fromRoute !== $fromHeader) {
            throw new AuthorizationException('The tenant in the route and the header do not match.');
        }

        return $fromRoute ?? $fromHeader;
    }

    public function allows(Authenticatable $user, string $tenantId): bool
    {
        $ability = (string) config('elgibor.tenancy.gate', '');
        $gate = $this->app->make(Gate::class)->forUser($user);

        return $ability !== '' && $gate->has($ability)
            ? $gate->allows($ability, [$tenantId])
            : $this->forUser($user) === $tenantId;
    }

    protected function stanclTenant(): ?string
    {
        $helper = 'tenancy'; // stancl/tenancy is optional: call its helper dynamically
        if (! config('elgibor.tenancy.stancl', true) || ! function_exists($helper)) {
            return null;
        }

        $tenancy = $helper();

        return $tenancy->initialized && $tenancy->tenant ? $this->key($tenancy->tenant->getTenantKey()) : null;
    }

    private function key(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

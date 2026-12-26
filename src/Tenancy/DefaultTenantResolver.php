<?php

namespace ElgiborSolution\Support\Tenancy;

use Closure;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Rules in config('elgibor.tenancy'); see config/elgibor.php. Bound as a scoped (per request / job) instance. */
class DefaultTenantResolver implements TenantResolver
{
    /** Request attribute naming the tenant of a request authenticated by the app's own service auth. */
    public const TRUSTED_ATTRIBUTE = 'elgibor.trusted_tenant';

    /** @var list<array{0: ?string}> runAs() overrides, innermost last */
    private array $overrides = [];

    public function __construct(protected Container $app)
    {
    }

    public function forUser(?Authenticatable $user): ?string
    {
        $attribute = (string) config('elgibor.tenancy.user_attribute', 'tenant_id');

        return $user === null || $attribute === '' ? null : $this->key(data_get($user, $attribute));
    }

    public function allows(Authenticatable $user, string $tenantId): bool
    {
        $ability = (string) config('elgibor.tenancy.gate', '');
        $gate = $this->app->make(Gate::class)->forUser($user);

        return $ability !== '' && $gate->has($ability)
            ? $gate->allows($ability, [$tenantId])
            : $this->forUser($user) === $tenantId;
    }

    public function named(Request $request): ?string
    {
        // Only package API routes may name a tenant; host routes and provider callbacks never do.
        if (PackageRoutes::packageOf($request) === null) {
            return null;
        }

        $parameter = config('elgibor.tenancy.route_parameter');
        $header = config('elgibor.tenancy.header');

        $fromRoute = is_string($parameter) && $parameter !== '' ? $this->routeKey($request->route($parameter)) : null;
        $fromHeader = is_string($header) && $header !== '' ? $this->key($request->header($header)) : null;

        if ($fromRoute !== null && $fromHeader !== null && $fromRoute !== $fromHeader) {
            throw new AuthorizationException('The tenant in the route and the header do not match.');
        }

        return $fromRoute ?? $fromHeader;
    }

    public function requested(Request $request): ?string
    {
        $named = $this->named($request);
        if ($named === null) {
            return null;
        }

        $trusted = $this->trusted($request);
        $user = $request->user();

        $allowed = match (true) {
            $trusted !== null => $named === $trusted,
            $user === null => false,
            default => $this->allows($user, $named),
        };

        if (! $allowed) {
            throw new AuthorizationException($user === null && $trusted === null
                ? 'A tenant was requested without an authenticated user.'
                : 'You do not have access to this tenant.');
        }

        return $named;
    }

    public function current(?Request $request = null): ?string
    {
        if ($this->overrides !== []) {
            return $this->overrides[array_key_last($this->overrides)][0];
        }

        $request ??= $this->app->bound('request') ? $this->app->make('request') : null;

        if ($request !== null) {
            $requested = $this->requested($request);
            if ($requested !== null) {
                return $requested;
            }

            $trusted = $this->trusted($request);
            if ($trusted !== null) {
                return $trusted;
            }
        }

        // Console/queue requests have no user resolver: fall back to the auth guard (Auth::setUser() in jobs).
        $own = $this->forUser($request?->user() ?? ($this->app->bound('auth') ? $this->app->make('auth')->user() : null));
        $initialized = $this->stanclTenant();
        if ($initialized !== null) {
            if ($own !== null && $own !== $initialized) {
                throw new AuthorizationException('You do not have access to this tenant.');
            }

            return $initialized;
        }

        return $own;
    }

    public function runAs(?string $tenant, Closure $callback): mixed
    {
        $this->overrides[] = [$this->key($tenant)];

        try {
            return $callback();
        } finally {
            array_pop($this->overrides);
        }
    }

    protected function trusted(Request $request): ?string
    {
        return $this->key($request->attributes->get(self::TRUSTED_ATTRIBUTE));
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

    /** Route value: scalar, a route-model-bound tenant (getTenantKey()) or model (getKey()); anything else is refused. */
    private function routeKey(mixed $value): ?string
    {
        if ($value === null || is_scalar($value)) {
            return $this->key($value);
        }
        if (is_object($value) && method_exists($value, 'getTenantKey')) {
            return $this->key($value->getTenantKey());
        }
        if ($value instanceof Model) {
            return $this->key($value->getKey());
        }

        throw new AuthorizationException('Unsupported tenant route parameter.');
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

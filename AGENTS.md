# elgiborsolution/laravel-support

Shared contracts for the Elgibor Laravel packages: JSON API envelope, package-scoped exception rendering,
standard route groups, tenant resolver, payment event contract, install-command helpers and CI lints.
Namespace `ElgiborSolution\Support`.

## Install

```bash
composer require elgiborsolution/laravel-support
php artisan vendor:publish --tag=elgibor-config   # optional, config/elgibor.php
```

- Provider `ElgiborSolution\Support\SupportServiceProvider` is auto-discovered. No migrations, routes or env keys
  required (optional `ELGIBOR_TENANT_USER_ATTRIBUTE`).
- Publish tag: `elgibor-config`.
- Every Elgibor package requires it; apps rarely use it directly except to change tenancy rules or listen to
  `PaymentReceived`.

## Public API

| Class | Purpose |
|---|---|
| `Http\ApiResponse` | `success(mixed $data = null, ?string $message = null, int $status = 200, array $headers = [])`, `created($data = null, ?string $message = null)`, `paginated(LengthAwarePaginator\|Paginator\|CursorPaginator\|ResourceCollection $page, ?string $message = null)`, `error(string $message, int $status, mixed $errors = null, ?string $code = null, array $headers = [])` → `JsonResponse` |
| `Http\PackageRoutes` | `api(string $configKey, Closure $routes, array $attributes = [])` (prefix + `middleware`, marks routes for envelope errors), `webhooks(string $configKey, Closure $routes, array $attributes = [])` (prefix + `webhook_middleware`, not marked), `packageOf(Request): ?string`, const `ACTION` = `elgibor_package` (route action key) |
| `Exceptions\ApiExceptionRenderer` | `render(Throwable, Request): ?JsonResponse`; registered by the provider with `ExceptionHandler::renderable()`; null for non-`api()` routes |
| `Contracts\ApiException` | Domain exceptions: `status(): int`, `errorCode(): string` → rendered with `code` |
| `Tenancy\TenantResolver` | `forUser(?Authenticatable): ?string`, `allows(Authenticatable, string $tenantId): bool`, `current(?Request = null): ?string` (throws `AuthorizationException`) |
| `Tenancy\DefaultTenantResolver` | Default binding (config `elgibor.tenancy.resolver`) |
| `Payments\PaymentReceived` | `provider()`, `channel()`, `reference()`, `amount(): string`, `currency()`, `paidAt(): DateTimeImmutable`, `tenant(): ?string`, `raw(): array`, `idempotencyKey()` |
| `Payments\DerivesIdempotencyKey` | Trait implementing `idempotencyKey()` |
| `Console\InstallsPackage` | Trait for `<pkg>:install {--force}`: `publishTags(array $tags)`, `permissionsHint(string $configKey)`, `nextSteps(array $steps)` |
| `Config\LegacyConfig` | `assertAbsent(string $package, array $removed)` → throws `Exceptions\LegacyConfigException` |
| `Lint\Lint` + `bin/esol-lint` | `readme(string $file): array`, `money(array $paths): array`; CLI `esol-lint readme [README.md]`, `esol-lint money <path>...` |

Routes: none.

## Config

`config/elgibor.php`, key `elgibor`:

- `tenancy.resolver`: class bound to `TenantResolver`.
- `tenancy.user_attribute`: user attribute holding the tenant key (`tenant_id`).
- `tenancy.header` (`X-Tenant`) / `tenancy.route_parameter` (`tenantId`): where a request may name a tenant; null disables.
- `tenancy.gate`: `elgibor.tenant-access`; when defined it decides access to a named tenant.
- `tenancy.trust_header_without_user`: false.
- `tenancy.stancl`: use the initialized stancl/tenancy tenant (true).

## Permissions

None.

## Events

None fired. `Payments\PaymentReceived` is implemented by the paid events of laravel-payment-bni / -bri / -bca.

## Testing in apps

- Envelope: assert with `assertExactJson(['status' => 422, 'message' => ..., 'data' => null, 'errors' => [...]])` or
  `assertJsonPath('data.id', ...)`.
- Tenancy: `actingAs($user)` with the user attribute set; define `Gate::define('elgibor.tenant-access', ...)` to test
  cross-tenant access; bind a stub `TenantResolver` to force a tenant.
- Payments: dispatch any `PaymentReceived` implementation (an anonymous class using `DerivesIdempotencyKey`) to test
  journal listeners without a bank package.

## Invariants (do not break)

- The renderer acts only on routes registered with `PackageRoutes::api()`; it must never change host-app responses
  or webhook responses (provider formats).
- Envelope keys and order: `status`, `message`, `data`, `errors`, then optional `meta` (pages), `code` (domain
  errors), `debug` (only with `app.debug`). `message` is never null. 500s never expose exception text unless `app.debug`.
- 404s never name the model class.
- Tenancy is secure by default: a client-named tenant is used only after the gate or user-attribute check; no user
  = 403 unless `trust_header_without_user`.
- `PaymentReceived::amount()` is a decimal string with exactly two decimals, never float; `idempotencyKey()` <= 191 chars.
- Install helpers are idempotent: never overwrite published files without `--force`, never migrate.
- Keep the package small: only what the shared contracts need. Changing a public signature = major for every package.

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Orchestra Testbench, tests in `tests/`, base `tests/TestCase.php`;
  `tests/Fakes/tenancy.php` defines a fake stancl `tenancy()` helper), `composer analyse` (PHPStan level 5 + baseline),
  `php bin/esol-lint readme README.md`, `composer validate --strict`, `composer audit`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; analyse + README lint in the 8.4/13 cell.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer; tags without prefix (`1.0.0`). Breaking = major.

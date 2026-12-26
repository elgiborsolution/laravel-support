# elgiborsolution/laravel-support

Small shared layer for the Elgibor Laravel packages, so every package answers, routes, resolves tenants
and reports payments the same way:

- `ApiResponse`: the JSON envelope `{status, message, data, errors}` (+ `meta` on pages, `code` on domain errors).
- `PackageRoutes`: standard route groups from `config('<pkg>.routes')`; errors on a package's API routes render
  as the envelope, the host app's other routes are untouched.
- `TenantResolver`: one contract and one config block for "which tenant does this request act in".
- `PaymentReceived`: one event contract for bank packages (BNI, BRI, BCA), so apps write journals one way.
- `InstallsPackage`: helpers for each package's `<pkg>:install` command.
- `LegacyConfig`: a package major fails at boot (with instructions) when the app still has removed config keys.
- `esol-lint`: CI checks for README headings and float use in money paths.

## Installation

```bash
composer require elgiborsolution/laravel-support
php artisan vendor:publish --tag=elgibor-config   # optional: config/elgibor.php (tenancy)
```

Packages require it themselves; apps only publish the config when they change tenancy rules.
The service provider is auto-discovered. No migrations, no routes. PHP ^8.3, Laravel 12 or 13.

## Configuration

`config/elgibor.php` (key `elgibor`) has one block, `tenancy`:

| Key | Default | Meaning |
|---|---|---|
| `resolver` | `DefaultTenantResolver` | Class bound to `TenantResolver`. |
| `user_attribute` | `tenant_id` (`ELGIBOR_TENANT_USER_ATTRIBUTE`) | User attribute (dot notation) holding the user's tenant key. |
| `header` | `X-Tenant` | Header naming a tenant; `null` disables. |
| `route_parameter` | `tenantId` | Route parameter naming a tenant; `null` disables. |
| `gate` | `elgibor.tenant-access` | When this Gate is defined it decides access to a named tenant (`fn ($user, string $tenantId)`). |
| `trust_header_without_user` | `false` | Accept a named tenant without an authenticated user. |
| `stancl` | `true` | Use the initialized stancl/tenancy tenant. |

### Response envelope

```php
use ElgiborSolution\Support\Http\ApiResponse;

return ApiResponse::success($model, 'Saved');            // 200
return ApiResponse::created($model);                      // 201, message "Created"
return ApiResponse::paginated($query->paginate($perPage)); // data = items, meta = page info
return ApiResponse::error('Period is locked.', 409, null, 'ACCOUNTING_PERIOD_LOCKED');
```

```json
{"status": 200, "message": "Saved", "data": {"id": 7}, "errors": null}
{"status": 200, "message": "OK", "data": [{"id": 1}], "errors": null,
 "meta": {"current_page": 1, "per_page": 15, "total": 42, "last_page": 3}}
{"status": 422, "message": "The name field is required.", "data": null,
 "errors": {"name": ["The name field is required."]}}
```

`message` is never null (defaults to the HTTP reason phrase). Simple pages have
`meta: {current_page, per_page, has_more}`, cursor pages `meta: {per_page, next_cursor, prev_cursor}`.

### Route groups

```php
use ElgiborSolution\Support\Http\PackageRoutes;

// config('accounting.routes') = ['enabled' => true, 'prefix' => 'api/accounting',
//                                'middleware' => ['api', 'auth:api'], 'webhook_middleware' => ['api']]
PackageRoutes::api('accounting', function () { /* app-facing routes */ });
PackageRoutes::webhooks('accounting', function () { /* provider callbacks */ });
PackageRoutes::api('approval-flow', $adminRoutes, ['prefix' => config('approval-flow.routes.admin_prefix')]);
```

`enabled` false registers nothing. A missing `routes.prefix` throws `LegacyConfigException` (an old published
config replaced the whole `routes` array). Missing `middleware` defaults to `['api', 'auth:api']`, missing
`webhook_middleware` to `['api']`.

Exceptions on `api()` routes render as the envelope: validation 422 (with `errors`), 401 `Unauthenticated.`,
403, 404 `Not found.` (never the model class), other HTTP exceptions with their status and headers,
`Contracts\ApiException` with its `status()` and `code`, anything else 500 `Server error.` (exception message and
`debug` only when `app.debug`). `HttpResponseException` and exceptions with their own `render()` keep their
response. Webhook groups and host routes keep Laravel's rendering. Exceptions are still reported as usual.

### Tenancy

```php
use ElgiborSolution\Support\Tenancy\TenantResolver;

$tenant = app(TenantResolver::class)->current($request); // ?string, AuthorizationException (403) if not allowed
$own = app(TenantResolver::class)->forUser($user);       // ?string, never reads the request
$ok = app(TenantResolver::class)->allows($user, $id);    // same check for a tenant named elsewhere (body field)
```

A tenant named by the route parameter or header is returned only when the gate allows it (or, without the gate,
when it equals the user's own tenant); route and header naming different tenants is a 403. Otherwise the
initialized stancl tenant is used (403 if the user's own tenant differs), else the user's own tenant.

### Install commands

```php
use ElgiborSolution\Support\Console\InstallsPackage;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'bni:install {--force : Overwrite already published files}';

    public function handle(): int
    {
        $this->publishTags(['bni-config', 'bni-migrations']); // skips existing files unless --force
        $this->permissionsHint('bni');                        // from config('bni.permissions')
        $this->nextSteps(['php artisan migrate', 'Set BNI_CLIENT_ID, BNI_VA_SECRET, BNI_VA_PREFIX in .env']);

        return self::SUCCESS;
    }
}
```

### Removed config keys

```php
LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', ['l3' => 'rename config/l3.php to config/loki.php']);
```

Throws `LegacyConfigException` listing every removed key still present.

## Permissions

None. The package registers no routes and checks no abilities itself.

## Events

None fired. `Payments\PaymentReceived` is the contract bank packages' paid events implement:

| Method | Returns |
|---|---|
| `provider()` | `bni`, `bri`, `bca`, ... |
| `channel()` | `va` or `qris` |
| `reference()` | provider payment request id |
| `amount()` | decimal string, two decimals (`"150000.00"`), never float |
| `currency()` | `IDR` |
| `paidAt()` | `DateTimeImmutable` |
| `tenant()` | tenant key or null |
| `raw()` | provider payload (no secrets) |
| `idempotencyKey()` | `{provider}:{channel}:{tenant\|-}:{reference}` (sha256 form above 191 chars); trait `DerivesIdempotencyKey` |

```php
Event::listen(PaymentReceived::class, function (PaymentReceived $payment) {
    app(JournalService::class)->journalByMapping([
        'service_code' => 'YOUR_PAYMENT_SERVICE',  // your laravel-accounting service + mapping keys
        'idempotency_key' => $payment->idempotencyKey(),
        'items' => [['mapping_key' => 'bank', 'amount' => $payment->amount()]],
    ]);
});
```

## Testing

```bash
composer install
composer test      # PHPUnit + Orchestra Testbench
composer analyse   # PHPStan level 5 (larastan) with baseline
php bin/esol-lint readme README.md
```

CI lints used by every package (after `composer update`):

```bash
vendor/bin/esol-lint readme README.md      # ## Installation, Configuration, Permissions, Events, Testing, Upgrading (in order)
vendor/bin/esol-lint money src/Services    # no (float), floatval, round/floor/ceil, float types, 'float' casts
```

Mark an intentional line with `// money-lint: ignore <reason>`.

## Upgrading

First release (1.0.0). Future breaking changes will be listed in UPGRADE.md.

## License

Apache-2.0. See [LICENSE](LICENSE).

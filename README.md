# elgibor-solution/laravel-support

Small shared layer for the Elgibor Laravel packages, so every package answers, routes, resolves tenants
and reports payments the same way:

- `ApiResponse`: the JSON envelope `{status, message, data, errors}` (+ `meta` on pages, `code` on domain errors),
  opt-in per app (`ELGIBOR_RESPONSE_ENVELOPE`, default off: every package answers exactly as before).
- `PackageRoutes`: standard route groups from `config('<pkg>.routes')`; with the envelope on, errors on a package's
  API routes render as the envelope, the host app's other routes are untouched.
- `TenantResolver`: one contract and one config block for "which tenant does this request act in".
- `PaymentReceived` + `Amount`: one event contract for bank packages (BNI, BRI), so apps write journals one way.
- `InstallsPackage`: helpers for each package's `<pkg>:install` command.
- `Sequence`: gapless document numbers (`INV/{YEAR}/{MONTH}/{SEQ:4}` -> `INV/2026/12/0001`), per tenant, one atomic
  statement per number on PostgreSQL/SQLite (two on MySQL/MariaDB).
- `HasLifecycle` + `Lifecycle`: a declarative status lifecycle on a model column (active -> idle -> resigned):
  permission per transition, row lock, history table, `LifecycleTransitioned` event after commit.
- `IndonesianRegionCode`: validation rule for official dotted region codes (`32.73.01.1002`) per level, with parent
  consistency.
- `LegacyConfig`: a package major fails loudly (with instructions) when the app still has removed config keys or env vars.
- `esol-lint`: CI checks for README headings and float use in money paths.

## Installation

```bash
composer require elgibor-solution/laravel-support
php artisan vendor:publish --tag=elgibor-config   # optional: config/elgibor.php (envelope, tenancy)
php artisan migrate                               # creates elgibor_sequences (Sequence), elgibor_lifecycle_history (HasLifecycle)
```

Packages require it themselves; apps only publish the config when they change tenancy rules. To switch every
Elgibor package to the envelope set `ELGIBOR_RESPONSE_ENVELOPE=true`.
The service provider is auto-discovered. No routes. PHP ^8.3, Laravel 12 or 13.
The provider loads two migrations, `elgibor_sequences` (for `Sequence`) and `elgibor_lifecycle_history` (for
`HasLifecycle`). To own them instead, publish them with `php artisan vendor:publish --tag=elgibor-migrations` and set
`elgibor.numbering.migrations` / `elgibor.lifecycle.migrations` to `false` (one switch per migration).

## Configuration

`config/elgibor.php` (key `elgibor`):

| Key | Default | Meaning |
|---|---|---|
| `responses.envelope` | `false` (`ELGIBOR_RESPONSE_ENVELOPE`) | Package API routes answer and render errors as the envelope. Off = legacy bodies and Laravel's rendering, byte-identical to the previous package versions. |
| `tenancy.resolver` | `DefaultTenantResolver` | Class bound to `TenantResolver`. |
| `tenancy.user_attribute` | `tenant_id` (`ELGIBOR_TENANT_USER_ATTRIBUTE`) | User attribute (dot notation) holding the user's tenant key. |
| `tenancy.header` | `X-Tenant` | Header naming a tenant (read on package routes only); `null` disables. |
| `tenancy.route_parameter` | `tenantId` | Route parameter naming a tenant (package routes only); `null` disables. |
| `tenancy.gate` | `elgibor.tenant-access` | When this Gate is defined it decides access to a named tenant (`fn ($user, string $tenantId)`). |
| `tenancy.stancl` | `true` | Use the initialized stancl/tenancy tenant. |
| `numbering.migrations` | `true` | The provider loads the `elgibor_sequences` migration; `false` when the app publishes it. |
| `lifecycle.migrations` | `true` | The provider loads the `elgibor_lifecycle_history` migration; `false` when the app publishes it. |
| `numbering.require_tenant` | `false` | `Sequence` throws `LogicException` when no tenant is passed and `TenantResolver::current()` is null, instead of using the shared `''` series. |

### Response envelope

Packages answer in both shapes; the legacy shape stays the default:

```php
use ElgiborSolution\Support\Http\ApiResponse;

return ApiResponse::enabled() ? ApiResponse::success($report) : response()->json($report); // package controllers

return ApiResponse::success($model, 'Saved');            // 200
return ApiResponse::created($model, null, ['Location' => $url]); // 201, message "Created"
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

`status` is always the HTTP status code (int); `message` is never null (defaults to the HTTP reason phrase). Simple pages have
`meta: {current_page, per_page, has_more}`, cursor pages `meta: {per_page, next_cursor, prev_cursor}`.

OpenAPI: with dedoc/scramble installed (packages' `composer openapi`), the
`ApiResponse::enabled() ? ApiResponse::x(...) : response()->json(...)` pattern documents both shapes (`anyOf`).
Scramble never reads the source of vendor classes, so the provider registers `Scramble\ApiResponseExtension`, which
types every call: `success()`/`created()` (`data` = the argument's type, `message` = the argument or the reason
phrase), `paginated()` (item type of the paginator or resource collection + `meta` of its kind) and `error()`
(`code` only when passed; optional when the argument is nullable, since a null code is omitted). Needs
dedoc/scramble >= 0.13 (tested with 0.13.55).
Boot `SupportServiceProvider` in the package's `tools/openapi.php` (`providers` knob). Keep the call inline in the
controller (a helper that hides the `ApiResponse` call needs its own return type).

### Route groups

```php
use ElgiborSolution\Support\Http\PackageRoutes;

// config('accounting.routes') = ['enabled' => true, 'prefix' => 'api/accounting',
//                                'middleware' => ['api', 'auth:api'], 'webhook_middleware' => ['api']]
PackageRoutes::api('accounting', function () { /* app-facing routes */ });
PackageRoutes::webhooks('accounting', function () { /* provider callbacks */ });
PackageRoutes::api('approval-flow', $adminRoutes, ['prefix' => config('approval-flow.routes.admin_prefix')]);
```

`enabled` false registers nothing (no prefix needed). A missing `routes.prefix` (an old published config replaced the
whole `routes` array) follows the `LegacyConfig` rules: it throws `LegacyConfigException` (HTTP, workers,
`route:cache`); in the maintenance commands it only warns and registers none of those routes. `api()` groups cannot be nested (`LogicException`).
Apps can mark their own routes so the envelope renderer also handles them:
`Route::group(PackageRoutes::marker('app'), fn () => ...)`. Missing `middleware` defaults to `['api', 'auth:api']`, missing
`webhook_middleware` to `['api']`.

With the envelope on, exceptions on `api()` routes render as the envelope: validation 422 (with `errors`), 401 `Unauthenticated.`,
403, 404 `Not found.` (never the model class, also for a 404 wrapping another exception), other HTTP exceptions
with their status and headers (5xx text is `Server error.` unless `app.debug`), `Contracts\ApiException` with its
`status()` and `code`, anything else 500 `Server error.` (exception message and `debug` only when `app.debug`). `HttpResponseException` and exceptions with their own `render()` keep their
response. Webhook groups and host routes keep Laravel's rendering. Exceptions are still reported as usual. Render callbacks
the app registers in `bootstrap/app.php` (`withExceptions(...)->render(...)`) run first and win. With the envelope
off the renderer does nothing.

### Tenancy

```php
use ElgiborSolution\Support\Tenancy\TenantResolver;

$tenants = app(TenantResolver::class);
$tenant = $tenants->current($request);   // ?string, AuthorizationException (403) if not allowed
$asked = $tenants->requested($request);  // only the tenant the request names (authorized), else null
$raw = $tenants->named($request);        // the named tenant, NOT authorized (look up a model first, then allows())
$own = $tenants->forUser($user);         // ?string, never reads the request
$ok = $tenants->allows($user, $id);      // same check for a tenant named elsewhere (body field, model key)
$tenants->runAs($schedule->tenant_id, fn () => $export->run()); // jobs/schedules: current() returns it inside
```

Order of `current()`: `runAs()` tenant; a tenant named by the route parameter or header, only on package routes
(`api()` groups or `marker()`), returned only when the gate allows it (or, without the gate, when it equals the
user's own tenant; route and header naming different tenants is a 403); the request attribute
`elgibor.trusted_tenant`; the initialized stancl tenant (403 if the user's own tenant differs); the user's own
tenant (the request's user; never the auth guard's user, which a long-running worker keeps across jobs: queued
jobs, listeners, schedules and commands name their tenant with `runAs()`). Without a user a named tenant must equal `elgibor.trusted_tenant`, which only the app's own service-auth
middleware may set (`$request->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, $tenant)`); else 403.
A route-model-bound `{tenantId}` works when the model has `getTenantKey()` (or is an Eloquent model); other objects 403.

### Document numbering

```php
use ElgiborSolution\Support\Numbering\Sequence;

DB::transaction(function () use ($invoice) {
    $invoice->number = Sequence::next('INV/{YEAR}/{MONTH}/{SEQ:4}', date: $invoice->date); // INV/2026/12/0001
    $invoice->save();
});

Sequence::next('PO/{BRANCH}/{YY}{MONTH}-{SEQ}', tokens: ['BRANCH' => $branch->code], tenant: $tenantKey);
Sequence::nextWithGaps('TICKET-{SEQ:6}');            // see below: gaps unless inside an open transaction
Sequence::peek('INV/{YEAR}/{MONTH}/{SEQ:4}');         // preview, takes nothing
Sequence::prepare('INV/{YEAR}/{MONTH}/{SEQ:4}', date: now()->addMonth()); // optional, outside a transaction
Sequence::seed('INV/{YEAR}/{MONTH}/{SEQ:4}', 1234, date: $date); // continue after numbers issued before (never lowers)
```

Signature: `next(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string`
(same for `nextWithGaps()` and `peek()`; `prepare(...): bool` (row created); `seed(string $format, int $lastValue, ...): bool`
(counter changed)). Also bound in the container as
`Numbering\SequenceGenerator` (singleton).

- Tokens: `{YEAR}` `{YY}` `{MONTH}` `{DAY}` (from `$date`, default now), `{SEQ}` (4 digits) or `{SEQ:n}` (1-20), and
  custom tokens from `$tokens` (`{BRANCH}`). Exactly one `{SEQ}`. Custom values must match `[A-Za-z0-9._-]{1,32}`;
  an unknown or invalid token throws `InvalidArgumentException`.
- Counter key = the format with every token filled in except `{SEQ}`, which is stored as `{SEQ}` whatever its width
  (`A/{SEQ}` and `A/{SEQ:6}` share one counter). A monthly format restarts every month and a yearly one every year.
  The number grows past the padding (`9999` -> `10000`); it never wraps. Key <= 191 bytes. Keys and tenants compare
  exactly (case and trailing spaces count, also on MySQL 8.0.17+/MariaDB: binary NO PAD collation). On MySQL
  < 8.0.17 the migration falls back to `utf8mb4_bin`: case still counts, but keys or tenants that differ only by
  trailing spaces share a counter.
- Scope `(tenant, key)`. Tenant defaults to `TenantResolver::current()`, or `''` when there is none. A queued job,
  command or schedule has no request: unless it passes `$tenant` or runs inside `runAs()`, it numbers in the shared
  `''` series, and once another tenant's documents use that series too, numbers repeat within each tenant's books.
  Set `elgibor.numbering.require_tenant` to `true` in multi-tenant apps to make that an exception.
- Gapless: `next()` must run inside a transaction on the connection it uses, else
  `Exceptions\SequenceOutsideTransactionException` (also after an implicit commit, e.g. DDL on MySQL). The counter row
  stays locked until commit, so a rollback (also of a savepoint) releases the number and concurrent callers for the
  same key wait (keep the transaction short).
- `nextWithGaps()` wraps `next()` in `DB::transaction(..., 3)`. Outside a transaction it commits at once, so a number
  is lost when the caller's later work fails (gaps). Inside an open transaction it joins it as a savepoint and is as
  gapless as `next()` there (the number is released only if the outer transaction rolls back).
- Locking: every number, the first of a new key included, locks only its own `(tenant, key)` row. A held counter
  never blocks other keys or tenants, and callers taking the first number of the same new key queue on that row
  without deadlocking (tested on MySQL 8.4 and PostgreSQL 16 with 8 processes, no retries). Still pass retries to
  the caller's transaction (`DB::transaction($fn, 3)`): a transaction that also locks other rows in a different order
  can deadlock, as with any locking write.
- `prepare()` (create a row ahead, value 0, idempotent) and `seed()` must run outside the app's transactions
  (scheduler, deploy or migration step). `prepare()` throws inside one: on MySQL its `INSERT IGNORE` would keep a
  shared lock that deadlocks with the `next()` that follows. Neither is needed for correctness.
- Storage: table `elgibor_sequences`, primary key `(tenant, key)` (no surrogate id, so the MySQL upsert has a single
  unique key and is safe for statement-based binlog). PostgreSQL and SQLite 3.35+: one statement per number,
  `INSERT ... ON CONFLICT (tenant, key) DO UPDATE ... RETURNING`. MySQL/MariaDB:
  `INSERT ... ON DUPLICATE KEY UPDATE last_value = LAST_INSERT_ID(last_value + 1)`, plus `SELECT LAST_INSERT_ID()`
  after an update (a new key needs only the insert). No `SELECT ... FOR UPDATE`. Other drivers throw `LogicException`.
- laravel-accounting keeps its own `acc_journal_sequences` (already correct and lock-safe); moving its counters
  would add risk for no gain.

### Status lifecycle

A status column with declared transitions, each guarded by a 3-segment permission. The model returns its
definition from `lifecycle()`:

```php
use ElgiborSolution\Support\Lifecycle\HasLifecycle;
use ElgiborSolution\Support\Lifecycle\Lifecycle;

class Salesman extends Model
{
    use HasLifecycle;

    public function lifecycle(): Lifecycle
    {
        // permissions: 'Module.Resource' -> each action's permission is 'DataSales.Salesmen.<Action>'
        return Lifecycle::make('status', permissions: 'DataSales.Salesmen', initial: 'active')
            ->transition('Idle', from: ['active'], to: 'idle', reasonRequired: true)
            ->transition('Activate', from: ['idle'], to: 'active')
            ->transition('Resign', from: ['active', 'idle'], to: 'resigned', reasonRequired: true);
    }
}

$salesman->transition('Idle', reason: 'Cuti', actor: $request->user());   // 403 / 422 as LifecycleException
Lifecycle::asSystem(fn () => $salesman->startLifecycle());              // approval listener: null -> active
$salesman->allowedTransitions($request->user());                        // ['Idle', 'Resign'] (no queries)
$salesman->canTransition('Resign', $request->user());                   // bool
$salesman->lifecycleHistory()->get();                                    // LifecycleHistory rows, oldest first
Salesman::query()->whereTransitionAllowed('Resign');                     // rows whose state allows Resign
```

The module spec's `lifecycle:` block maps 1:1 onto `Lifecycle::fromArray($block, permissions: 'DataSales.Salesmen')`
(keys `field`, `initial`, `tenant_attribute`, `transitions: [{action, from, to, permission, reason_required}]`;
unknown keys throw). A transition's own `permission` wins over the prefix; without either, the definition throws.

- `transition(string $action, ?string $reason = null, ?Authenticatable $actor = null): static`. Checks, in order:
  the action exists (422 `LIFECYCLE_TRANSITION_NOT_ALLOWED`); the actor holds the permission via
  `$actor->can($permission, $model)` and may access the model's tenant (`TenantResolver::allows()`, when the model's
  `tenant_id` is set), else 403 `LIFECYCLE_FORBIDDEN` (before the state, so it is not revealed); a required reason is
  present after trimming (422 `LIFECYCLE_REASON_REQUIRED`). Then, in one transaction on the model's connection
  (3 attempts on deadlock; a savepoint inside an open transaction): `SELECT ... FOR UPDATE` on the row, the
  permission and tenant checks run again against the locked row (403 still before the state; the caller's instance
  may be stale or altered), the current state must be a `from` state (422 `LIFECYCLE_TRANSITION_NOT_ALLOWED`), the status is saved (model events
  fire), a history row is written, and `LifecycleTransitioned` is dispatched after the outermost commit (never on
  rollback). The caller's instance gets the new status and `updated_at`; if an outer transaction later rolls back,
  that instance still shows the new status (reload it with `refresh()`).
- The lifecycle only guards changes made through it: a direct update of the status column (`update()`,
  `fill()`, mass assignment) bypasses permission, history and event. Keep the column out of `$fillable` and out of
  your FormRequests' `validated()` data, and change it only through `transition()` / `startLifecycle()`.
- Soft-deleted rows cannot be transitioned (`ModelNotFoundException`, 404). Other global scopes are not applied to
  the lock query; the tenant check covers tenancy.
- Actor: `null` throws `LogicException` unless the code runs inside `Lifecycle::asSystem(fn () => ...)` (queued
  jobs, schedules, listeners); the history then stores no actor. An actor passed inside `asSystem()` is still
  authorized. The flag is a static counter (per process, restored in `finally`): it is not isolated between
  coroutines (Octane with Swoole/OpenSwoole coroutines), so do not run request code concurrently with `asSystem()` there.
- `startLifecycle(?Authenticatable $actor = null)` sets `initial` from null or any state outside the lifecycle
  (e.g. `pending`), with history action `start` (`Lifecycle::START`). It checks no permission: call it from trusted
  code such as the approval listener. Once in a lifecycle state it is 422.
- Concurrency: the row lock and the re-check mean two racing requests can never both leave `active`; a stale model
  in memory is checked against the locked row (tested with 8 processes on MySQL 8.4 and PostgreSQL 16).
- History: table `elgibor_lifecycle_history` (id, tenant, subject_type (morph class), subject_id (string: integer
  and UUID keys), field, action, from_state, to_state, reason, actor_type, actor_id, created_at), indexed by
  `(subject_type, subject_id, id)` and `(tenant, created_at)`. The tenant is the model's `tenant_id`, else
  `TenantResolver::current()`, else `''`.
- Limit `reason` length in your FormRequest (e.g. `max:1000`); the column is `text`.
- States match `[A-Za-z0-9_.-]{1,64}`, actions are StudlyCase (they are the permission's Action segment).

### Indonesian region codes

```php
use ElgiborSolution\Support\Validation\IndonesianRegionCode;

'ktp_province' => ['required', new IndonesianRegionCode('province')],
'ktp_city' => ['required', new IndonesianRegionCode('city', parent: 'ktp_province')],
'ktp_district' => ['required', new IndonesianRegionCode('district', parent: 'ktp_city')],
'ktp_village' => ['required', new IndonesianRegionCode('subdistrict', parent: 'ktp_district')],
```

Official Kemendagri dotted codes as used by `@elgiborsolution/indonesian-regions`: `province` `32`, `city` `32.73`,
`district` `32.73.01`, `subdistrict` (kelurahan/desa, the default level) `32.73.01.1002` (ASCII digits only).
`parent` is the dot path of another request field; when that field is a non-empty string (or an integer, e.g. a
JSON `32`) the code must lie inside it (`32.73.01.1002` inside `32.73`); an empty or absent parent is not checked
(use `required`). In repeaters each `*` takes the attribute's index:
`'addresses.*.village' => [new IndonesianRegionCode('subdistrict', parent: 'addresses.*.district')]` compares each
row with its own district. The rule checks the
format only, not that the code exists in the dataset.

### Install commands

```php
use ElgiborSolution\Support\Console\InstallsPackage;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'bni:install {--force : Overwrite already published files}';

    public function handle(): int
    {
        $this->publishTags(['bni-config']);                   // skips existing files unless --force
        if (! $this->publishedMigrationExists('_create_bni_billings_table.php')) {
            $this->publishTags(['bni-migrations']);           // timestamped copies: guard against duplicates
        }
        $this->permissionsHint('bni');                        // from config('bni.permissions')
        $this->nextSteps(['php artisan migrate', 'Set BNI_CLIENT_ID, BNI_VA_SECRET, BNI_VA_PREFIX in .env']);

        return self::SUCCESS;
    }
}
```

Migrations registered with `publishesMigrations()` get a new timestamp on every publish, so use
`publishedMigrationExists()` (or plain `publishes()`) to keep reruns idempotent.

### Removed config keys

```php
// package config file: remember which removed env vars are set (survives config:cache, stores names only)
'removed_env' => LegacyConfig::env(['ACCOUNTING_TENANCY_REQUIRE_GATE']),

// service provider register(): your own install command, under the same config key(s) you check
LegacyConfig::installCommand('accounting', 'accounting:install');

// service provider boot()
LegacyConfig::assertAbsent('elgibor-solution/laravel-accounting', 'accounting', [
    'routes.api_prefix' => 'use accounting.routes.prefix',
    'tenancy.header' => ['use elgibor.tenancy.header', 'X-Tenant'], // only when changed from the old default
], ['ACCOUNTING_TENANCY_REQUIRE_GATE' => 'define Gate elgibor.tenant-access instead']);
LegacyConfig::assertAbsent('elgibor-solution/laravel-loki-logging', 'l3', ['' => 'rename config/l3.php to config/loki.php']);
```

Paths are relative to the config key (`''` = the whole key). A removed key counts when its value is non-null (and,
with an old default, differs from it). `LegacyConfigException` listing everything found is thrown
everywhere (HTTP, queue workers, scheduled commands, `route:cache`/`optimize`/`config:cache`, `migrate`), so nothing runs
or gets cached with a stale config. Only these maintenance commands warn instead (log + STDERR), so the app can be
fixed: `package:discover`, `vendor:publish`, `config:clear`, `cache:clear`, `optimize:clear`, `route:clear`,
`about`, `list`, `help` (`LegacyConfig::MAINTENANCE_COMMANDS`), plus the install command a package declared with
`LegacyConfig::installCommand($configKey, $command)`, and only for findings under that config key (the `routes`
check of `PackageRoutes` uses the same key). Any other `*:install` (e.g. `passport:install`, another package's
install) throws, because it would run with the stale config. A package that declares nothing gets no install
exception; its users republish with `vendor:publish --force` instead.

## Permissions

None of its own. The package registers no routes. `HasLifecycle` checks the permissions the app declares in each
lifecycle definition (e.g. `DataSales.Salesmen.Idle`) with the actor's `can()`; declare them in the app's or
module's `permissions` config so laravel-authentication's `sync-permissions` creates them.

## Events

`Lifecycle\LifecycleTransitioned` (implements `ShouldDispatchAfterCommit`, `SerializesModels`), fired by every
committed transition and by `startLifecycle()`: public `subject` (the model), `field`, `action` (`start` for
`startLifecycle()`), `from` (?string), `to`, `reason` (?string), `actor` (?Authenticatable, null for system),
`tenant` (string, `''` when none), `historyId` (int).

`Payments\PaymentReceived` is the contract bank packages' paid events implement (one event per
signature-verified, first-time settled payment, fired after commit; getters return values captured at settle time):

| Method | Returns |
|---|---|
| `provider()` | `bni`, `bri`, ... |
| `channel()` | `va` or `qris` |
| `reference()` | provider payment request id |
| `amount()` | decimal string, two decimals (`"150000.00"`, see `Amount::normalize()`), never float |
| `currency()` | ISO 4217 from the payload, else the provider's only currency (`IDR`) |
| `verified()` | amount checked against a stored bill (false only where the package allows unbilled payments) |
| `paidAt()` | `DateTimeImmutable`: provider time, else settle time |
| `tenant()` | tenant key or null (never `''` or `'default'`) |
| `raw()` | provider payload (no secrets) |
| `idempotencyKey()` | `{provider}:{channel}:{tenant}:{reference}`, tenant empty when null, parts rawurlencoded (sha256 form above 191 chars); trait `DerivesIdempotencyKey` |

A queued listener (register with `Event::listen(PaymentReceived::class, WritePaymentJournal::class)`):

```php
use ElgiborSolution\Support\Payments\PaymentReceived;
use Illuminate\Contracts\Queue\ShouldQueue;

class WritePaymentJournal implements ShouldQueue
{
    public function handle(PaymentReceived $payment): void
    {
        if (! $payment->verified()) {
            return; // or route to manual review
        }

        app(JournalService::class)->journalByMapping([
            'service_code' => 'YOUR_PAYMENT_SERVICE',  // your laravel-accounting service + mapping keys
            'idempotency_key' => $payment->idempotencyKey(),
            'items' => [['mapping_key' => 'bank', 'amount' => $payment->amount()]],
        ]);
    }
}
```

## Testing

Lifecycle: test against the real tables (`RefreshDatabase`/`DatabaseMigrations`); `Event::fake([LifecycleTransitioned::class])`
to assert the event; wrap system calls in `Lifecycle::asSystem()`. No fake: the row lock is the behaviour under test.

`Sequence::fake()` (testing env only) swaps in `Testing\SequenceFake`: an in-memory counter with the same formats
and validation, no table and no transaction needed; `issued()` and `assertIssued('INV/2026/12/0001')`.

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

Real databases (CI job "Full suite + concurrency"): `SUPPORT_TEST_DATABASE=support_test_x SUPPORT_TEST_DRIVER=mysql|pgsql`
(+ `SUPPORT_TEST_HOST`, `_PORT`, `_USER`, `_PASSWORD`) runs the whole suite there, including the race test
(8 PHP processes take 500 numbers; no duplicates, no gaps, rolled-back numbers are reissued) and the lifecycle race
tests (8 processes on one row: exactly one wins the same transition; concurrent toggling leaves an unbroken history
chain).

## Performance

`vendor/bin/phpunit --group performance` (excluded from `composer test`). `Sequence::next()` sends one statement
per number on PostgreSQL/SQLite; MySQL/MariaDB add `SELECT LAST_INSERT_ID()` after the first. Numbers per second, measured 2026-12-27 in CI (GitHub
`ubuntu-latest` runner, PHP 8.4, MySQL 8.4 / PostgreSQL 16 as service containers on tmpfs, job "Full suite +
concurrency"); runs on shared runners vary by up to about 1.5x:

| Driver | One transaction per number | Statement only (one transaction) | Contended: 8 processes, one key |
|---|---|---|---|
| PostgreSQL 16 | 1,181 | 1,789 | 1,964 |
| MySQL 8.4 | 1,045 | 1,831 | 1,646 |

SQLite (in memory, local 2 vCPU Xeon Gold 6138 VM): 6,810 / 10,737 numbers per second.

Contended throughput is bounded by the commit rate on the one locked row; distinct keys or tenants scale independently.

`transition()` (own transaction: lock-read, update, history insert; 3 queries), transitions per second on one row,
measured 2026-12-28 in the same CI job: MySQL 8.4 721, PostgreSQL 16 688. SQLite in memory (local 2 vCPU Xeon Gold
6138 VM): 551. `allowedTransitions()` runs no queries of its own.

## Upgrading

1.2.0 adds the `elgibor_sequences` migration, loaded by the provider: run `php artisan migrate` (see UPGRADE.md).
1.x stays strictly compatible: public signatures, config keys and the envelope shape
(pinned by tests) only change in a major, listed in UPGRADE.md. Classes marked `@internal` (`ApiExceptionRenderer`,
`Lint`) are not part of that promise.

## License

Apache-2.0. See [LICENSE](LICENSE).

# elgibor-solution/laravel-support

Shared contracts for the Elgibor Laravel packages: JSON API envelope, package-scoped exception rendering,
standard route groups, tenant resolver, payment event contract, gapless numbering, status lifecycle, Indonesian
region-code rule, install-command helpers and CI lints.
Namespace `ElgiborSolution\Support`.

## Install

```bash
composer require elgibor-solution/laravel-support
php artisan vendor:publish --tag=elgibor-config   # optional, config/elgibor.php
```

- Provider `ElgiborSolution\Support\SupportServiceProvider` is auto-discovered. No routes. Two migrations, each with
  its own switch: `elgibor_sequences` (`elgibor.numbering.migrations`) and `elgibor_lifecycle_history`
  (`elgibor.lifecycle.migrations`), both default true (publish tag `elgibor-migrations`). Optional
  env: `ELGIBOR_RESPONSE_ENVELOPE` (default false), `ELGIBOR_TENANT_USER_ATTRIBUTE`.
- Publish tags: `elgibor-config`, `elgibor-migrations`.
- Every Elgibor package requires it; apps rarely use it directly except to change tenancy rules or listen to
  `PaymentReceived`.

## Public API

| Class | Purpose |
|---|---|
| `Http\ApiResponse` | `enabled(): bool` (config `elgibor.responses.envelope`), `success(mixed $data = null, ?string $message = null, int $status = 200, array $headers = [])`, `created($data = null, ?string $message = null, array $headers = [])`, `paginated(LengthAwarePaginator\|Paginator\|CursorPaginator\|ResourceCollection $page, ?string $message = null)`, `error(string $message, int $status, mixed $errors = null, ?string $code = null, array $headers = [])` → `JsonResponse` |
| `Http\PackageRoutes` | `api(string $configKey, Closure $routes, array $attributes = [])` (prefix + `middleware`, marks routes for envelope errors; `LogicException` when nested; missing `routes.prefix` → `LegacyConfig::raise()`: throws, except warn + register nothing in maintenance commands), `webhooks(string $configKey, Closure $routes, array $attributes = [])` (prefix + `webhook_middleware`, not marked), `marker(string $owner): array` (group attributes marking app routes), `packageOf(Request): ?string`, const `ACTION` = `elgibor_package` (route action key) |
| `Exceptions\ApiExceptionRenderer` | `@internal`. `render(Throwable, Request): ?JsonResponse`; registered by the provider with `ExceptionHandler::renderable()` (app callbacks run first); null when the envelope is off or the route is unmarked |
| `Contracts\ApiException` | Domain exceptions: `status(): int`, `errorCode(): string` → rendered with `code` |
| `Tenancy\TenantResolver` | `forUser(?Authenticatable): ?string`, `allows(Authenticatable, string $tenantId): bool`, `named(Request): ?string` (unauthorized), `requested(Request): ?string`, `current(?Request = null): ?string` (both throw `AuthorizationException`), `runAs(?string $tenant, Closure): mixed` |
| `Tenancy\DefaultTenantResolver` | Default binding (config `elgibor.tenancy.resolver`, scoped); const `TRUSTED_ATTRIBUTE` = `elgibor.trusted_tenant` |
| `Payments\PaymentReceived` | `provider()`, `channel()`, `reference()`, `amount(): string`, `currency()`, `verified(): bool`, `paidAt(): DateTimeImmutable`, `tenant(): ?string`, `raw(): array`, `idempotencyKey()` |
| `Payments\DerivesIdempotencyKey` | Trait implementing `idempotencyKey()` |
| `Payments\Amount` | `normalize(string\|int): string` → `"150000.00"`; throws `InvalidArgumentException` on floats/signs/>2 decimals |
| `Console\InstallsPackage` | Trait for `<pkg>:install {--force}`: `publishTags(array $tags)`, `publishedMigrationExists(string $suffix)`, `permissionsHint(string $configKey)`, `nextSteps(array $steps)` |
| `Config\LegacyConfig` | `env(array $names): array` (call in config files), `assertAbsent(string $package, string $configKey, array $removed, array $removedEnv = [])` → `Exceptions\LegacyConfigException` everywhere except a warning in `MAINTENANCE_COMMANDS` and the install command declared for that config key; `installCommand(string $configKey, string $command)` (call in `register()`); `raise(LegacyConfigException, ?string $configKey = null)` (`@internal`, same semantics, used by `PackageRoutes`) |
| `Scramble\ApiResponseExtension` (`@internal`) | dedoc/scramble return-type extension for every `ApiResponse` call (`success`, `created`, `paginated`, `error`); registered by the provider only when Scramble is installed (inert at runtime) |
| `Numbering\Sequence` (facade of `Numbering\SequenceGenerator`, singleton) | `next(string $format, ?string $tenant = null, ?CarbonInterface $date = null, array $tokens = [], ?string $connection = null): string` (inside a transaction on that connection, else `Exceptions\SequenceOutsideTransactionException`), `nextWithGaps(...)` (`DB::transaction(..., 3)`: own transaction, or a savepoint of an open one, then as gapless as that), `peek(...)` (no increment, write PDO), `prepare(...): bool` (creates the row, value 0, idempotent; outside a transaction only), `seed(string $format, int $lastValue, ...): bool` (only raises; true when changed); `fake(): Testing\SequenceFake` |
| `Lifecycle\Lifecycle` (final) | Definition: `make(string $field, ?string $permissions = null, ?string $initial = null, string $tenantAttribute = 'tenant_id'): self` (`$permissions` = `'Module.Resource'` prefix), `fromArray(array $config, ?string $permissions = null): self` (spec `lifecycle:` block: `field`, `initial`, `tenant_attribute`, `transitions[{action, from, to, permission?, reason_required?}]`; unknown keys throw), `transition(string $action, string\|array $from, string $to, ?string $permission = null, bool $reasonRequired = false): self`, `transitions(): array<string, Transition>`, `find(string $action): ?Transition`, `initialState(): ?string`, `states(): list<string>`, public readonly `field`, `tenantAttribute`; engine `apply(Model, string $action, ?string $reason = null, ?Authenticatable $actor = null): void`, `start(Model, ?Authenticatable $actor = null): void`, `allowed(Model, ?Authenticatable): list<Transition>`; static `asSystem(Closure): mixed`, `inSystemContext(): bool`; const `START` = `start`. Invalid definitions throw `InvalidArgumentException` |
| `Lifecycle\Transition` (final) | readonly `action`, `from` (list), `to`, `permission`, `reasonRequired`; `allowsFrom(?string): bool` |
| `Lifecycle\HasLifecycle` (trait) | abstract `lifecycle(): Lifecycle`; `transition(string $action, ?string $reason = null, ?Authenticatable $actor = null): static`, `startLifecycle(?Authenticatable $actor = null): static`, `allowedTransitions(?Authenticatable $user): list<string>`, `canTransition(string $action, ?Authenticatable $user): bool`, `lifecycleHistory(): Builder<LifecycleHistory>`, scope `whereTransitionAllowed(string $action)` |
| `Lifecycle\LifecycleException` | `HttpException` + `ApiException`; consts/codes `FORBIDDEN` = `LIFECYCLE_FORBIDDEN` (403), `NOT_ALLOWED` = `LIFECYCLE_TRANSITION_NOT_ALLOWED` (422, also unknown action), `REASON_REQUIRED` = `LIFECYCLE_REASON_REQUIRED` (422) |
| `Lifecycle\LifecycleTransitioned` | Event, `ShouldDispatchAfterCommit`, `SerializesModels`: public `subject` (Model), `field`, `action`, `?from`, `to`, `?reason`, `?actor` (Authenticatable), `tenant` (string), `historyId` (int) |
| `Lifecycle\LifecycleHistory` | Eloquent model of `elgibor_lifecycle_history` (const `TABLE`; no `updated_at`; guarded) |
| `Validation\IndonesianRegionCode` (final) | `ValidationRule` + `DataAwareRule`: `__construct(string $level = 'subdistrict', ?string $parent = null)`; levels (consts) `province` `NN`, `city` `NN.NN`, `district` `NN.NN.NN`, `subdistrict` `NN.NN.NN.NNNN`; `$parent` = dot path of a request field (each `*` replaced by the attribute's segment at that position) whose non-empty string or integer value must prefix the code + `.`; format only, not existence |
| `Lint\Lint` (`@internal`) + `bin/esol-lint` | `readme(string $file): array`, `money(array $paths): array`; CLI `esol-lint readme [README.md]`, `esol-lint money <path>...` |

Routes: none.

## Config

`config/elgibor.php`, key `elgibor`:

- `responses.envelope`: false (`ELGIBOR_RESPONSE_ENVELOPE`). Off = legacy bodies + Laravel rendering everywhere.
- `tenancy.resolver`: class bound to `TenantResolver`.
- `tenancy.user_attribute`: user attribute holding the tenant key (`tenant_id`).
- `tenancy.header` (`X-Tenant`) / `tenancy.route_parameter` (`tenantId`): where a request may name a tenant (package routes only); null disables.
- `tenancy.gate`: `elgibor.tenant-access`; when defined it decides access to a named tenant.
- `tenancy.stancl`: use the initialized stancl/tenancy tenant (true).
- `numbering.migrations`: the provider loads the `elgibor_sequences` migration (true).
- `numbering.require_tenant`: throw when no tenant is passed and the resolver returns null (false).
- `lifecycle.migrations`: the provider loads the `elgibor_lifecycle_history` migration (true).

## Permissions

None of its own. `HasLifecycle` checks the app-declared 3-segment permission of each transition via `can()`.

## Events

`Lifecycle\LifecycleTransitioned` after every committed transition / `startLifecycle()` (after the outermost commit). `Payments\PaymentReceived` is implemented by the paid events of laravel-payment-bni / -bri.

## Testing in apps

- Envelope: assert with `assertExactJson(['status' => 422, 'message' => ..., 'data' => null, 'errors' => [...]])` or
  `assertJsonPath('data.id', ...)`.
- Envelope: set `config(['elgibor.responses.envelope' => true])` in tests of the envelope mode; packages test both modes.
- Tenancy: `actingAs($user)` with the user attribute set; define `Gate::define('elgibor.tenant-access', ...)` to test
  cross-tenant access; wrap code in `runAs('t1', ...)` or bind a stub `TenantResolver` to force a tenant.
- Payments: dispatch any `PaymentReceived` implementation (an anonymous class using `DerivesIdempotencyKey`) to test
  journal listeners without a bank package.

## Invariants (do not break)

- The envelope is opt-in: with `elgibor.responses.envelope` false the renderer returns null and packages answer
  byte-identically to their legacy shape.
- The renderer acts only on marked routes (`PackageRoutes::api()` / `marker()`); it must never change host-app
  responses or webhook responses (provider formats). App render callbacks win.
- Envelope keys and order: `status`, `message`, `data`, `errors`, then optional `meta` (pages), `code` (domain
  errors), `debug` (only with `app.debug`). `message` is never null. `status` is always the HTTP int. 5xx never expose exception text unless `app.debug`.
- 404s never name the model class (also when wrapping a previous exception).
- TenantResolver: `runAs()` wins and always restores (finally); header/route are read only on package routes; a
  client-named tenant is used only after the gate or user-attribute check; no user = 403 unless it equals the
  `elgibor.trusted_tenant` request attribute (set only by app middleware, never from client input); `named()` never
  authorizes, so callers must `allows()` after their model lookup; unsupported route objects = 403.
- PaymentReceived: fired once per verified, first-time settlement, after commit; getters return plain values captured
  at settle time (queued listeners must not need a model re-fetch); `amount()` is a decimal string with exactly two
  decimals, never float; `tenant()` is never `''`/`'default'`; `idempotencyKey()` <= 191 chars, parts rawurlencoded,
  format never changes in 1.x (it is stored in journals).
- Install helpers are idempotent: never overwrite published files without `--force`, never migrate.
- LegacyConfig: throws everywhere (HTTP, workers, route:cache, scheduled commands) except the maintenance commands and the package's own declared install command (never any `*:install`), which warn (command read from argv: providers boot before it resolves); env checks read `<key>.removed_env` (config:cache safe).
- `current()` never reads the auth guard (stale user in long-running workers): background work must use `runAs()`.
- Scramble does not analyze vendor source: any new `ApiResponse` method needs a case in `Scramble\ApiResponseExtension` (tests/ScrambleTest.php).
- Sequence: `elgibor_sequences` PRIMARY KEY `(tenant, key)`, no surrogate id, binary NO PAD collation on MySQL 8.0.17+
  (`utf8mb4_0900_bin`) / MariaDB (`utf8mb4_nopad_bin`); older MySQL falls back to `utf8mb4_bin` (PAD SPACE). One
  upsert per number: `ON CONFLICT ... RETURNING` (PostgreSQL/SQLite), `ON DUPLICATE KEY UPDATE last_value =
  LAST_INSERT_ID(last_value + 1)` + `SELECT LAST_INSERT_ID()` when 2 rows are affected (MySQL; 1 = inserted = value 1).
  Keep it upsert-first: an UPDATE-first that misses takes a gap lock and two callers on one new key deadlock
  (tests/SequenceConcurrencyTest.php covers that and cross-tenant blocking). Never `SELECT ... FOR UPDATE`.
  `prepare()` throws inside a transaction. `next()` refuses to run unless the PDO is in a transaction (gapless: the row lock is
  held until commit, a rollback releases the number); key = format with every token filled in and `{SEQ:n}` stored
  as `{SEQ}`, <= 191 bytes; custom token values `[A-Za-z0-9._-]{1,32}`; tenant <= 64, default
  `TenantResolver::current() ?? ''`; the counter never wraps and `seed()` never lowers it. Race test:
  tests/SequenceConcurrencyTest.php (real DB only).
- Lifecycle: authorization (permission via `$actor->can($permission, $model)` + `TenantResolver::allows()` when the
  model has a non-empty tenant attribute) runs before any state read, once on the caller's instance and again on the
  locked row inside the transaction (never trust the in-memory model); a null actor throws `LogicException` unless
  inside `Lifecycle::asSystem()` (static depth counter, restored in `finally`); never default to "system" silently.
  The write is `SELECT ... FOR UPDATE` + re-check `from` against the locked row + `save()` on the locked instance +
  history insert, all in one `transaction(..., 3)` on the model's connection (lock query drops global scopes but
  excludes soft-deleted rows); the event implements
  `ShouldDispatchAfterCommit`. History `subject_id` is a string (cast the key: PostgreSQL rejects varchar = integer).
  Race tests: tests/LifecycleConcurrencyTest.php (real DB only; removing the lock fails both tests). `start()` checks
  no permission (trusted callers only). Exception codes are API: never rename.
- IndonesianRegionCode: ASCII digits only (`[0-9]`, `\z`); format per level matches the npm dataset (38/514/7,285/
  83,762 codes, all `NN`/`NN.NN`/`NN.NN.NN`/`NN.NN.NN.NNNN`); no dataset bundled (no existence check).
- Keep the package small: only what the shared contracts need. 1.x is strictly compatible; changing a public
  signature = major for every package.

## Working on this repo

- `composer install`, `composer test` (PHPUnit + Orchestra Testbench, tests in `tests/`, base `tests/TestCase.php`;
  `tests/Fakes/tenancy.php` defines a fake stancl `tenancy()` helper; `tests/ScrambleTest.php` generates a spec with the
  pinned dev dependency `dedoc/scramble` 0.13.55), `composer analyse` (PHPStan level 5 + baseline),
  `php bin/esol-lint readme README.md`, `composer validate --strict`, `composer audit`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; analyse + README lint in the 8.4/13 cell; job
  "Full suite + concurrency" runs everything on MySQL 8.4 and PostgreSQL 16 (`SUPPORT_TEST_DATABASE`,
  `SUPPORT_TEST_DRIVER`, `_HOST`, `_PORT`, `_USER`, `_PASSWORD`) plus `phpunit --group performance` (benchmark,
  excluded from `composer test`).
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer; tags without prefix (`1.0.0`). Breaking = major.

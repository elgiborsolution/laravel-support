# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [1.3.0] - Unreleased

### Added

- Status lifecycle: `Lifecycle\HasLifecycle` (trait) + `Lifecycle\Lifecycle` (definition, fluent `make()->transition()`
  or `fromArray()` for the module spec's `lifecycle:` block) + `Lifecycle\Transition`. `transition($action, reason:,
  actor:)` checks the transition's 3-segment permission with the actor's `can()` and the actor's tenant access,
  the required reason, then locks the row (`SELECT ... FOR UPDATE`), re-checks the current state, saves it and writes
  a history row in one transaction. `startLifecycle()` enters the initial state. A null actor is accepted only inside
  `Lifecycle::asSystem()`. Query helpers `allowedTransitions($user)`, `canTransition()`, `lifecycleHistory()`, scope
  `whereTransitionAllowed()`. Authorization is re-checked against the locked row; soft-deleted rows are refused.
- `Lifecycle\LifecycleException` (`HttpException` + `ApiException`): `LIFECYCLE_FORBIDDEN` (403),
  `LIFECYCLE_TRANSITION_NOT_ALLOWED` (422), `LIFECYCLE_REASON_REQUIRED` (422).
- Event `Lifecycle\LifecycleTransitioned`, dispatched after commit.
- Migration `elgibor_lifecycle_history` (model `Lifecycle\LifecycleHistory`), loaded by the provider (config
  `elgibor.lifecycle.migrations`, default true), publishable with tag `elgibor-migrations`.
- Validation rule `Validation\IndonesianRegionCode`: dotted Kemendagri code format per level (province, city,
  district, subdistrict) and parent consistency (wildcard parents in repeaters, integer parents); format only.

### Changed

- The provider loads each migration file under its own switch (`numbering.migrations`, `lifecycle.migrations`)
  instead of the whole directory; apps that switched numbering off keep it off.

## [1.2.0] - 2026-12-27

### Added

- `Numbering\Sequence` (facade; `Numbering\SequenceGenerator` singleton): gapless document numbers per
  `(tenant, key)`: `next()`, `nextWithGaps()`, `peek()`, `prepare()`, `seed()`. Tokens `{YEAR}` `{YY}` `{MONTH}`
  `{DAY}` `{SEQ}`/`{SEQ:n}` (one counter whatever the width) and validated custom tokens; the counter key restarts
  with the date tokens in the format. One atomic upsert per number (`ON CONFLICT ... RETURNING` on
  PostgreSQL/SQLite; `ON DUPLICATE KEY UPDATE` + `SELECT LAST_INSERT_ID()` after an update on MySQL/MariaDB); every
  number locks only its own row. `next()` outside a
  transaction throws `Exceptions\SequenceOutsideTransactionException`. Config `elgibor.numbering.require_tenant`
  (default false) refuses numbers without a tenant.
- Migration `elgibor_sequences` (primary key `(tenant, key)`, binary NO PAD collation on MySQL 8.0.17+/MariaDB, `utf8mb4_bin`
  on older MySQL), loaded by
  the provider (config `elgibor.numbering.migrations`, default true), publishable with tag `elgibor-migrations`.
- `Testing\SequenceFake` (`Sequence::fake()`, testing env only).
- CI job "Full suite + concurrency" on MySQL 8.4 and PostgreSQL 16 (8-process race test) and a `performance`
  test group (numbers per second, README "Performance").

## [1.1.0] - 2026-12-26

### Added

- `LegacyConfig::installCommand(string $configKey, string $command)`: a package declares its own `<pkg>:install`;
  stale config under that key only warns there.

### Fixed

- `LegacyConfig` no longer treats every `*:install` command as maintenance: a third-party install
  (`passport:install`) or another package's install ran with a stale config after only a warning. Now only the
  install command declared for the config key of the finding warns; any other `*:install` throws. Packages that
  have not declared one get no install exception (their users republish with `vendor:publish --force`).
  Calls of the 1.0 API keep working unchanged.

## [1.0.0] - 2026-12-26

### Added

- Config `elgibor.responses.envelope` (`ELGIBOR_RESPONSE_ENVELOPE`, default false): the envelope is opt-in per app.
- `Http\ApiResponse`: JSON envelope `{status, message, data, errors}` with `meta` for pages and `code` for domain errors; `enabled()`.
- `Http\PackageRoutes`: `api()` / `webhooks()` route groups from `config('<pkg>.routes')` (`enabled`, `prefix`, `middleware`, `webhook_middleware`); `marker()` for app routes.
- `Exceptions\ApiExceptionRenderer`: envelope errors (422/401/403/404/HTTP/domain/500) only on marked routes and only when the envelope is enabled (internal).
- `Contracts\ApiException` for domain exceptions with a status and a stable error code.
- `Tenancy\TenantResolver` (`forUser`, `allows`, `named`, `requested`, `current`, `runAs`) + `DefaultTenantResolver`, config block `elgibor.tenancy` (secure by default, trusted-tenant request attribute).
- `Payments\PaymentReceived` contract (with `verified()`) + `DerivesIdempotencyKey` trait + `Amount::normalize()`.
- `Console\InstallsPackage` trait for `<pkg>:install` commands.
- `Config\LegacyConfig::assertAbsent()` / `env()` + `LegacyConfigException` (throws everywhere except a short list of maintenance commands, which warn).
- `bin/esol-lint` (`readme`, `money`) for package CI.
- OpenAPI (pilot laravel-approval-flow 2.0): `Scramble\ApiResponseExtension` types every `ApiResponse` call for
  dedoc/scramble (which never analyzes vendor source): `success()`/`created()` (`data` = argument type),
  `paginated()` (item type + `meta`) and `error()` (`code` only when passed). Registered only when Scramble is
  installed; inert at runtime. Dev dependency `dedoc/scramble` 0.13.55 (pinned).
- composer `branch-alias` `dev-main` → `1.x-dev`, so packages can require `^1.0@dev` before the tag.

### Fixed (found by the pilot)

- A pre-standard published `routes` block (no `prefix`) no longer breaks every artisan command: `PackageRoutes` follows
  the `LegacyConfig` rules. New `@internal` `LegacyConfig::raise()`.
- `LegacyConfig` throws in the console too (a warning let `route:cache` cache a route table without the package
  routes), except in the maintenance commands (`LegacyConfig::MAINTENANCE_COMMANDS`, `<pkg>:install`).
- `DefaultTenantResolver::current()` documents that it never uses the auth guard's user (stale across jobs in
  long-running workers); background work uses `runAs()`.
- Scramble extension registered only when its extension interface exists; `conflict` with `dedoc/scramble <0.13`.
  A nullable `code` argument documents `code` as optional.
- `.gitattributes` keeps tests and dev files out of dist archives.

# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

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
- `Config\LegacyConfig::assertAbsent()` / `env()` + `LegacyConfigException` (throws on HTTP and queue, warns in console).
- `bin/esol-lint` (`readme`, `money`) for package CI.
- OpenAPI (pilot laravel-approval-flow 2.0): `Scramble\ApiResponseExtension` types every `ApiResponse` call for
  dedoc/scramble (which never analyzes vendor source): `success()`/`created()` (`data` = argument type),
  `paginated()` (item type + `meta`) and `error()` (`code` only when passed). Registered only when Scramble is
  installed; inert at runtime. Dev dependency `dedoc/scramble` 0.13.55 (pinned).
- composer `branch-alias` `dev-main` → `1.x-dev`, so packages can require `^1.0@dev` before the tag.

### Fixed (found by the pilot)

- A pre-standard published `routes` block (no `prefix`) no longer breaks every artisan command: `PackageRoutes` follows
  the `LegacyConfig` rules (throw on HTTP, warn and register nothing in the console). New `@internal`
  `LegacyConfig::raise()`.
- `DefaultTenantResolver::current()` falls back to the auth guard's user when the request has no user resolver
  (console, queue jobs that log a user in).

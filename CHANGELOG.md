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

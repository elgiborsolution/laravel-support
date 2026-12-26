# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [1.0.0] - 2026-12-26

### Added

- `Http\ApiResponse`: JSON envelope `{status, message, data, errors}` with `meta` for pages and `code` for domain errors.
- `Http\PackageRoutes`: `api()` / `webhooks()` route groups from `config('<pkg>.routes')` (`enabled`, `prefix`, `middleware`, `webhook_middleware`).
- `Exceptions\ApiExceptionRenderer`: envelope errors (422/401/403/404/HTTP/domain/500) only on `PackageRoutes::api()` routes.
- `Contracts\ApiException` for domain exceptions with a status and a stable error code.
- `Tenancy\TenantResolver` (`forUser`, `allows`, `current`) + `DefaultTenantResolver`, config block `elgibor.tenancy` (secure by default).
- `Payments\PaymentReceived` contract + `DerivesIdempotencyKey` trait.
- `Console\InstallsPackage` trait for `<pkg>:install` commands.
- `Config\LegacyConfig::assertAbsent()` + `LegacyConfigException`.
- `bin/esol-lint` (`readme`, `money`) for package CI.

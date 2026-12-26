<?php

namespace ElgiborSolution\Support\Http;

use Closure;
use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use LogicException;

/**
 * Standard route groups from config('<package>.routes') = [enabled, prefix, middleware, webhook_middleware].
 * api() groups are marked: they may name a tenant (TenantResolver::named()) and, when the app enabled the
 * envelope, their errors render as the envelope. webhooks() groups are never marked (provider formats).
 */
final class PackageRoutes
{
    /** Route action key holding the config key of the package (or app area) that owns an API route. */
    public const ACTION = 'elgibor_package';

    /**
     * App-facing API routes: prefix + middleware from config. Pass $attributes to override
     * (e.g. a second prefix, extra middleware appended by the package). Must not be nested in another api() group.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function api(string $package, Closure $routes, array $attributes = []): void
    {
        $config = self::config($package);
        if ($config === null) {
            return;
        }

        foreach (Router::getGroupStack() as $group) {
            if (isset($group[self::ACTION])) {
                throw new LogicException("PackageRoutes::api('{$package}') is nested inside the '{$group[self::ACTION]}' API group; register it at top level.");
            }
        }

        Router::group(array_merge(
            ['prefix' => $config['prefix'], 'middleware' => $config['middleware'] ?? ['api', 'auth:api']],
            $attributes,
            self::marker($package),
        ), $routes);
    }

    /**
     * Provider callbacks (bank, SendGrid, Meta, GoSend...): prefix + webhook_middleware, not marked,
     * so they answer in the provider's format and never read a tenant header. Each handler verifies
     * the signature itself.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function webhooks(string $package, Closure $routes, array $attributes = []): void
    {
        $config = self::config($package);
        if ($config === null) {
            return;
        }

        Router::group(array_merge(
            ['prefix' => $config['prefix'], 'middleware' => $config['webhook_middleware'] ?? ['api']],
            $attributes,
        ), $routes);
    }

    /**
     * Group attributes that mark routes as package API routes. Apps use it for their own routes
     * that should behave like package routes: Route::group(PackageRoutes::marker('app') + [...], ...).
     *
     * @return array<string, string>
     */
    public static function marker(string $owner): array
    {
        return [self::ACTION => $owner];
    }

    /** Owner of the request's route when it is a marked API route, else null. */
    public static function packageOf(Request $request): ?string
    {
        $route = $request->route();
        $package = $route instanceof Route ? $route->getAction(self::ACTION) : null;

        return is_string($package) && $package !== '' ? $package : null;
    }

    /** @return array{enabled: true, prefix: string, middleware?: array<int, mixed>, webhook_middleware?: array<int, mixed>}|null null when disabled */
    private static function config(string $package): ?array
    {
        $config = config("{$package}.routes");

        if (is_array($config) && array_key_exists('enabled', $config) && ! $config['enabled']) {
            return null;
        }

        // A published pre-standard config replaces the whole `routes` array (mergeConfigFrom is shallow).
        // Same semantics as LegacyConfig: HTTP throws; console warns and registers no routes, so artisan still works.
        if (! is_array($config) || ! array_key_exists('prefix', $config)) {
            LegacyConfig::raise(new LegacyConfigException("config('{$package}.routes.prefix') is missing. Republish or update config/{$package}.php (see the package's UPGRADE.md)."), $package);

            return null;
        }

        $config['enabled'] = true;
        $config['prefix'] = trim((string) $config['prefix'], '/');

        return $config;
    }
}

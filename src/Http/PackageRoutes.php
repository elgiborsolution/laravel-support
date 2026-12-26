<?php

namespace ElgiborSolution\Support\Http;

use Closure;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * Standard route groups from config('<package>.routes') = [enabled, prefix, middleware, webhook_middleware].
 * api() groups are marked so their errors render as the envelope; webhooks() keep provider formats.
 */
final class PackageRoutes
{
    /** Route action key holding the config key of the package that owns an API route. */
    public const ACTION = 'elgibor_package';

    /**
     * App-facing API routes: prefix + middleware from config, errors as the envelope.
     * Pass $attributes to override (e.g. a second prefix, extra middleware appended by the package).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function api(string $package, Closure $routes, array $attributes = []): void
    {
        $config = self::config($package);
        if (! $config['enabled']) {
            return;
        }

        Router::group(array_merge(
            ['prefix' => $config['prefix'], 'middleware' => $config['middleware'] ?? ['api', 'auth:api']],
            $attributes,
            [self::ACTION => $package],
        ), $routes);
    }

    /**
     * Provider callbacks (bank, SendGrid, Meta, GoSend...): prefix + webhook_middleware, not marked,
     * so they answer in the provider's format. Each handler verifies the signature itself.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function webhooks(string $package, Closure $routes, array $attributes = []): void
    {
        $config = self::config($package);
        if (! $config['enabled']) {
            return;
        }

        Router::group(array_merge(
            ['prefix' => $config['prefix'], 'middleware' => $config['webhook_middleware'] ?? ['api']],
            $attributes,
        ), $routes);
    }

    /** Config key of the package owning the request's route when it is an api() route, else null. */
    public static function packageOf(Request $request): ?string
    {
        $route = $request->route();
        $package = $route instanceof Route ? $route->getAction(self::ACTION) : null;

        return is_string($package) && $package !== '' ? $package : null;
    }

    /** @return array{enabled: bool, prefix: string, middleware?: array<int, mixed>, webhook_middleware?: array<int, mixed>} */
    private static function config(string $package): array
    {
        $config = config("{$package}.routes");

        // A published pre-standard config replaces the whole `routes` array (mergeConfigFrom is shallow).
        if (! is_array($config) || ! array_key_exists('prefix', $config)) {
            throw new LegacyConfigException("config('{$package}.routes.prefix') is missing. Republish or update config/{$package}.php (see the package's UPGRADE.md).");
        }

        $config['enabled'] = (bool) ($config['enabled'] ?? true);
        $config['prefix'] = trim((string) $config['prefix'], '/');

        return $config;
    }
}

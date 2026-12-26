<?php

namespace ElgiborSolution\Support\Config;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Clean breaks without silent fallbacks: a package major calls assertAbsent() in boot() for its removed
 * config keys and env vars. Everything fails with LegacyConfigException (HTTP, queue workers, route:cache,
 * scheduled commands) except the maintenance commands below, which only warn so the app can still be fixed.
 */
final class LegacyConfig
{
    /** Console commands that only warn; plus each package's own install command (installCommand()). */
    public const MAINTENANCE_COMMANDS = [
        'package:discover', 'vendor:publish', 'config:clear', 'cache:clear', 'optimize:clear', 'route:clear',
        'about', 'list', 'help',
    ];

    /** @var array<string, string> config key => that package's install command */
    private static array $installCommands = [];

    /**
     * Declares the package's own `<pkg>:install` command (call in register()), so stale config of THIS config key
     * only warns there. Any other `*:install` (passport:install, another package's) throws like a normal command.
     */
    public static function installCommand(string $configKey, string $command): void
    {
        self::$installCommands[$configKey] = $command;
    }

    /**
     * Call from the package config file so removed env vars are still seen after config:cache:
     *   'removed_env' => LegacyConfig::env(['ACCOUNTING_TENANCY_REQUIRE_GATE']),
     * Stores only which names are set, never their values.
     *
     * @param  list<string>  $names
     * @return array<string, true>
     */
    public static function env(array $names): array
    {
        $set = [];
        foreach ($names as $name) {
            if (env($name) !== null) { // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig (only ever called from config files)
                $set[$name] = true;
            }
        }

        return $set;
    }

    /**
     * @param  string  $package  composer name, used in the message
     * @param  string  $configKey  top-level config key the paths are relative to ('' path = the whole key)
     * @param  array<string, string|array{0: string, 1: mixed}>  $removed  path => instruction, or path => [instruction, old default];
     *                                                                     with an old default the key only counts when set to a different, non-null value
     * @param  array<string, string>  $removedEnv  env name => instruction (read from config("<configKey>.removed_env"))
     */
    public static function assertAbsent(string $package, string $configKey, array $removed, array $removedEnv = []): void
    {
        $found = [];
        foreach ($removed as $path => $rule) {
            [$instead, $hasDefault, $default] = is_array($rule) ? [$rule[0], true, $rule[1]] : [$rule, false, null];
            $full = $path === '' ? $configKey : "{$configKey}.{$path}";
            $value = config($full);

            if ($value !== null && (! $hasDefault || $value != $default)) {
                $found[] = "- config {$full}: {$instead}";
            }
        }
        foreach ($removedEnv as $name => $instead) {
            if (config("{$configKey}.removed_env.{$name}")) {
                $found[] = "- env {$name}: {$instead}";
            }
        }

        if ($found === []) {
            return;
        }

        self::raise(new LegacyConfigException("{$package}: your config still uses removed settings (see the package's UPGRADE.md):\n".implode("\n", $found)), $configKey);
    }

    /**
     * Throws, except in MAINTENANCE_COMMANDS and the install command declared for $configKey, which only warn (log + STDERR).
     *
     * @internal shared by assertAbsent() and PackageRoutes
     */
    public static function raise(LegacyConfigException $exception, ?string $configKey = null): void
    {
        if (! app()->runningInConsole() || ! self::isMaintenanceCommand($configKey)) {
            throw $exception;
        }

        Log::warning($exception->getMessage());
        if (defined('STDERR')) {
            fwrite(STDERR, 'WARNING '.$exception->getMessage().PHP_EOL);
        }
    }

    private static function isMaintenanceCommand(?string $configKey): bool
    {
        // Providers boot before the command is resolved, so read it from argv (bare `artisan` lists commands).
        $command = (new ArgvInput)->getFirstArgument() ?? 'list';

        return in_array($command, self::MAINTENANCE_COMMANDS, true)
            || ($configKey !== null && (self::$installCommands[$configKey] ?? null) === $command);
    }
}

<?php

namespace ElgiborSolution\Support\Config;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Clean breaks without silent fallbacks: a package major calls assertAbsent() in boot() for its removed
 * config keys and env vars. HTTP requests and queued jobs fail with LegacyConfigException; other console
 * commands (composer scripts, about, <pkg>:install, migrate) only warn, so the app can still be fixed.
 */
final class LegacyConfig
{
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

        self::raise(new LegacyConfigException("{$package}: your config still uses removed settings (see the package's UPGRADE.md):\n".implode("\n", $found)));
    }

    /**
     * Throws on HTTP; in the console only warns (log + STDERR) and refuses every queued job with the exception.
     *
     * @internal shared by assertAbsent() and PackageRoutes
     */
    public static function raise(LegacyConfigException $exception): void
    {
        if (! app()->runningInConsole()) {
            throw $exception;
        }

        Log::warning($exception->getMessage());
        if (defined('STDERR')) {
            fwrite(STDERR, 'WARNING '.$exception->getMessage().PHP_EOL);
        }
        // Queue workers run in the console too: refuse jobs instead of processing them with a stale config.
        Event::listen(JobProcessing::class, fn () => throw $exception);
    }
}

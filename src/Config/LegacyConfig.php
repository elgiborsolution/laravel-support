<?php

namespace ElgiborSolution\Support\Config;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;

/** Clean breaks without silent fallbacks: a package major calls this in boot() for its removed keys. */
final class LegacyConfig
{
    /**
     * @param  string  $package  composer name, used in the message
     * @param  array<string, string>  $removed  dot path => what to do instead
     *
     * @throws LegacyConfigException when any removed key is still configured
     */
    public static function assertAbsent(string $package, array $removed): void
    {
        $found = [];
        foreach ($removed as $path => $instead) {
            if (config()->has($path)) {
                $found[] = "- {$path}: {$instead}";
            }
        }

        if ($found !== []) {
            throw new LegacyConfigException("{$package}: your config still uses removed keys (see the package's UPGRADE.md):\n".implode("\n", $found));
        }
    }
}

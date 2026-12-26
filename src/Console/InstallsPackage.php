<?php

namespace ElgiborSolution\Support\Console;

use Illuminate\Support\Arr;

/**
 * Helpers for a package's `<pkg>:install {--force}` command. Idempotent: publishing skips files
 * that already exist unless --force is given; nothing is migrated or overwritten silently.
 *
 * @mixin \Illuminate\Console\Command
 */
trait InstallsPackage
{
    /** @param  list<string>  $tags */
    protected function publishTags(array $tags): void
    {
        $force = $this->hasOption('force') && (bool) $this->option('force');

        foreach ($tags as $tag) {
            $this->call('vendor:publish', ['--tag' => $tag, '--force' => $force]);
        }
    }

    /** Tells the app how to create the package's abilities (config('<key>.permissions'), nested allowed). */
    protected function permissionsHint(string $configKey): void
    {
        $abilities = array_values(array_unique(array_filter(
            Arr::flatten((array) config("{$configKey}.permissions", [])),
            fn ($ability) => is_string($ability) && $ability !== '',
        )));

        if ($abilities === []) {
            return;
        }

        if ($this->getApplication()?->has('authentication:sync-permissions')) {
            $this->line('Permissions: run <comment>php artisan authentication:sync-permissions</comment> ('.count($abilities).' abilities).');

            return;
        }

        $this->line('Permissions: define Gates (or install elgibor-solution/laravel-authentication) for: '.implode(', ', $abilities));
    }

    /** @param  list<string>  $steps */
    protected function nextSteps(array $steps): void
    {
        if ($steps === []) {
            return;
        }

        $this->info('Next steps:');
        foreach ($steps as $i => $step) {
            $this->line(($i + 1).'. '.$step);
        }
    }
}

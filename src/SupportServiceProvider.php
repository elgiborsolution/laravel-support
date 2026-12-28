<?php

namespace ElgiborSolution\Support;

use ElgiborSolution\Support\Exceptions\ApiExceptionRenderer;
use ElgiborSolution\Support\Numbering\SequenceGenerator;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Throwable;

class SupportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/elgibor.php', 'elgibor');

        $this->app->singleton(ApiExceptionRenderer::class);
        $this->app->singleton(SequenceGenerator::class);
        // scoped: runAs() state never leaks between requests or jobs.
        $this->app->scoped(TenantResolver::class, fn ($app) => $app->make(config('elgibor.tenancy.resolver')));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/elgibor.php' => config_path('elgibor.php')], 'elgibor-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'elgibor-migrations');
        }
        // One switch per migration, so an app that published one keeps loading the other.
        $migrations = __DIR__.'/../database/migrations/';
        if (config('elgibor.numbering.migrations', true)) {
            $this->loadMigrationsFrom($migrations.'2026_12_27_000000_create_elgibor_sequences_table.php');
        }
        if (config('elgibor.lifecycle.migrations', true)) {
            $this->loadMigrationsFrom($migrations.'2026_12_28_000000_create_elgibor_lifecycle_history_table.php');
        }

        // Inactive unless elgibor.responses.envelope; then only marked package routes are affected.
        // App render callbacks registered earlier (withExceptions) run first and win.
        $handler = $this->app->make(ExceptionHandler::class);
        if (method_exists($handler, 'renderable')) { // @phpstan-ignore function.alreadyNarrowedType (contract has no renderable())
            $handler->renderable(fn (Throwable $e, Request $request) => $this->app->make(ApiExceptionRenderer::class)->render($e, $request));
        }

        // OpenAPI: exact envelope schemas for every ApiResponse call when dedoc/scramble is installed (packages' `composer openapi`).
        // interface check: the extension API it implements (tested against 0.13.55; composer conflicts with <0.13).
        if (class_exists(\Dedoc\Scramble\Scramble::class) && interface_exists(\Dedoc\Scramble\Infer\Extensions\StaticMethodReturnTypeExtension::class)) {
            \Dedoc\Scramble\Scramble::registerExtension(Scramble\ApiResponseExtension::class);
        }
    }
}

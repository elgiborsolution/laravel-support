<?php

namespace ElgiborSolution\Support;

use ElgiborSolution\Support\Exceptions\ApiExceptionRenderer;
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
        $this->app->bind(TenantResolver::class, fn ($app) => $app->make(config('elgibor.tenancy.resolver')));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/elgibor.php' => config_path('elgibor.php')], 'elgibor-config');
        }

        // Scoped inside the renderer: only routes registered with PackageRoutes::api() are affected.
        $handler = $this->app->make(ExceptionHandler::class);
        if (method_exists($handler, 'renderable')) { // @phpstan-ignore function.alreadyNarrowedType (contract has no renderable())
            $handler->renderable(fn (Throwable $e, Request $request) => $this->app->make(ApiExceptionRenderer::class)->render($e, $request));
        }
    }
}

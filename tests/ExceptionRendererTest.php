<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Contracts\ApiException;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Contracts\Debug\ExceptionHandler;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TeapotException extends RuntimeException
{
}

class ExceptionRendererTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('demo.routes', ['enabled' => true, 'prefix' => 'api/demo', 'middleware' => []]);
        $app['config']->set('elgibor.responses.envelope', true);

        // Simulates bootstrap/app.php withExceptions(): registered before the support provider boots.
        $app->afterResolving(ExceptionHandler::class, function ($handler) {
            $handler->renderable(fn (TeapotException $e) => response()->json(['app' => 'wins'], 418));
        });
    }

    protected function defineRoutes($router): void
    {
        $throw = [
            'validation' => fn () => Validator::make([], ['name' => 'required'])->validate(),
            'unauthenticated' => fn () => throw new AuthenticationException,
            'forbidden' => fn () => throw new AuthorizationException,
            'missing-model' => fn () => throw (new ModelNotFoundException)->setModel('App\\Secret\\Model', [5]),
            'abort-404' => fn () => abort(404, 'Data picker not found.'),
            'abort-404-empty' => fn () => abort(404),
            'throttled' => fn () => abort(429, '', ['Retry-After' => '30']),
            'domain' => fn () => throw new class('Period is locked.') extends RuntimeException implements ApiException
            {
                public function status(): int
                {
                    return 409;
                }

                public function errorCode(): string
                {
                    return 'PERIOD_LOCKED';
                }
            },
            'crash' => fn () => throw new RuntimeException('SQLSTATE secret detail'),
            'unavailable' => fn () => abort(503, 'Redis at 10.0.0.5 down'),
            'wrapped-404' => fn () => throw new NotFoundHttpException('No query results for App\\Secret', new RuntimeException('x')),
            'app-callback' => fn () => throw new TeapotException('teapot'),
            'custom-response' => fn () => throw new HttpResponseException(response('teapot', 418)),
        ];

        PackageRoutes::api('demo', function () use ($throw) {
            foreach ($throw as $uri => $action) {
                Route::get($uri, $action);
            }
            Route::prefix('nested')->group(fn () => Route::get('crash', $throw['crash']));
        });

        // Host app route: must keep Laravel's own rendering.
        Route::get('host/crash', $throw['crash']);
        Route::get('host/missing-model', $throw['missing-model']);
    }

    public function test_validation_error(): void
    {
        $this->getJson('api/demo/validation')->assertStatus(422)->assertExactJson([
            'status' => 422,
            'message' => 'The name field is required.',
            'data' => null,
            'errors' => ['name' => ['The name field is required.']],
        ]);
    }

    public function test_auth_errors(): void
    {
        $this->get('api/demo/unauthenticated')->assertStatus(401)
            ->assertExactJson(['status' => 401, 'message' => 'Unauthenticated.', 'data' => null, 'errors' => null]);
        $this->getJson('api/demo/forbidden')->assertStatus(403)
            ->assertExactJson(['status' => 403, 'message' => 'This action is unauthorized.', 'data' => null, 'errors' => null]);
    }

    public function test_not_found_never_leaks_the_model_class(): void
    {
        $this->getJson('api/demo/missing-model')->assertStatus(404)
            ->assertExactJson(['status' => 404, 'message' => 'Not found.', 'data' => null, 'errors' => null]);
        $this->getJson('api/demo/abort-404')->assertStatus(404)->assertJsonPath('message', 'Data picker not found.');
        $this->getJson('api/demo/abort-404-empty')->assertStatus(404)->assertJsonPath('message', 'Not found.');
    }

    public function test_wrapped_404_and_5xx_text_are_hidden(): void
    {
        config(['app.debug' => false]);
        $this->getJson('api/demo/wrapped-404')->assertStatus(404)->assertJsonPath('message', 'Not found.');
        $this->getJson('api/demo/unavailable')->assertStatus(503)
            ->assertExactJson(['status' => 503, 'message' => 'Server error.', 'data' => null, 'errors' => null]);
    }

    public function test_app_render_callbacks_registered_first_win(): void
    {
        $this->getJson('api/demo/app-callback')->assertStatus(418)->assertExactJson(['app' => 'wins']);
    }

    public function test_envelope_off_keeps_legacy_rendering_byte_identical(): void
    {
        config(['app.debug' => false]);
        $legacy = [];
        foreach (['crash', 'missing-model', 'validation', 'forbidden', 'domain'] as $uri) {
            config(['elgibor.responses.envelope' => false]);
            $package = $this->getJson("api/demo/{$uri}");
            $legacy[$uri] = [$package->status(), $package->getContent()];
        }

        // Same exceptions on a host route (never enveloped) render identically.
        $this->assertSame([500, $this->getJson('host/crash')->getContent()], $legacy['crash']);
        $this->assertSame($this->getJson('host/missing-model')->getContent(), $legacy['missing-model'][1]);
        $this->assertSame(422, $legacy['validation'][0]);
        $this->assertStringNotContainsString('"status"', $legacy['validation'][1]);
        $this->assertStringNotContainsString('"status"', $legacy['forbidden'][1]);
        $this->assertSame(500, $legacy['domain'][0], 'domain exceptions are the package\'s own business in legacy mode');
    }

    public function test_http_exception_keeps_headers(): void
    {
        $this->getJson('api/demo/throttled')->assertStatus(429)
            ->assertHeader('Retry-After', '30')
            ->assertJsonPath('message', 'Too Many Requests');
    }

    public function test_domain_exception_carries_code(): void
    {
        $this->getJson('api/demo/domain')->assertStatus(409)->assertExactJson([
            'status' => 409, 'message' => 'Period is locked.', 'data' => null, 'errors' => null, 'code' => 'PERIOD_LOCKED',
        ]);
    }

    public function test_server_error_hides_details_unless_debug(): void
    {
        config(['app.debug' => false]);
        $this->getJson('api/demo/crash')->assertStatus(500)
            ->assertExactJson(['status' => 500, 'message' => 'Server error.', 'data' => null, 'errors' => null]);
        $this->getJson('api/demo/nested/crash')->assertStatus(500)->assertJsonPath('message', 'Server error.');

        config(['app.debug' => true]);
        $this->getJson('api/demo/crash')->assertStatus(500)
            ->assertJsonPath('message', 'SQLSTATE secret detail')
            ->assertJsonPath('debug.exception', RuntimeException::class);
    }

    public function test_http_response_exception_is_left_alone(): void
    {
        $this->get('api/demo/custom-response')->assertStatus(418)->assertSee('teapot');
    }

    public function test_host_routes_keep_laravel_rendering(): void
    {
        config(['app.debug' => false]);
        $this->getJson('host/crash')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        $this->getJson('host/missing-model')->assertStatus(404)->assertJsonMissingPath('status');
    }
}

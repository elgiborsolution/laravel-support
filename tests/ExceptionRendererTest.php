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
use RuntimeException;

class ExceptionRendererTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('demo.routes', ['enabled' => true, 'prefix' => 'api/demo', 'middleware' => []]);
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

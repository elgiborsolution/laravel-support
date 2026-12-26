<?php

namespace ElgiborSolution\Support\Exceptions;

use ElgiborSolution\Support\Contracts\ApiException;
use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Renders exceptions as the envelope, only when the app enabled the envelope and only on routes
 * marked by PackageRoutes. Returns null everywhere else, so legacy rendering and the host app's other
 * responses never change. Render callbacks the app registered earlier (bootstrap/app.php withExceptions)
 * run first and win.
 *
 * @internal registered by SupportServiceProvider; not part of the public API
 */
final class ApiExceptionRenderer
{
    public function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! ApiResponse::enabled() || PackageRoutes::packageOf($request) === null || $e instanceof HttpResponseException) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => $e->response === null
                ? ApiResponse::error($e->getMessage(), $e->status, $e->errors())
                : null,
            $e instanceof AuthenticationException => ApiResponse::error('Unauthenticated.', 401),
            $e instanceof AuthorizationException => ApiResponse::error($e->getMessage() ?: 'This action is unauthorized.', $e->status() ?? 403),
            $e instanceof ApiException => ApiResponse::error($e->getMessage(), $e->status(), null, $e->errorCode()),
            $e instanceof ModelNotFoundException, $e instanceof RecordsNotFoundException => ApiResponse::error('Not found.', 404),
            $e instanceof HttpExceptionInterface => $this->http($e),
            default => $this->server($e),
        };
    }

    private function http(HttpExceptionInterface $e): JsonResponse
    {
        $status = $e->getStatusCode();
        $message = $e->getMessage();

        // A wrapped cause (e.g. ModelNotFoundException naming the model class) never reaches the client.
        if ($status === 404 && ($message === '' || $e->getPrevious() !== null)) {
            $message = 'Not found.';
        }

        // 5xx text may carry internals: hidden unless app.debug.
        if ($status >= 500 && ! config('app.debug')) {
            $message = 'Server error.';
        }

        return ApiResponse::error($message !== '' ? $message : (Response::$statusTexts[$status] ?? 'Error'), $status, null, null, $e->getHeaders());
    }

    private function server(Throwable $e): JsonResponse
    {
        if (! config('app.debug')) {
            return ApiResponse::error('Server error.', 500);
        }

        $response = ApiResponse::error($e->getMessage() !== '' ? $e->getMessage() : 'Server error.', 500);
        $response->setData($response->getData(true) + [
            'debug' => ['exception' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine()],
        ]);

        return $response;
    }
}

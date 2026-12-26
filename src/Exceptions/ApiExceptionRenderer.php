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
 * Renders exceptions as the envelope, only on routes registered with PackageRoutes::api().
 * Returns null everywhere else, so the host app's other responses never change.
 */
final class ApiExceptionRenderer
{
    public function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (PackageRoutes::packageOf($request) === null || $e instanceof HttpResponseException) {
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

        // Laravel turns ModelNotFoundException into a 404 whose message names the model class.
        if ($status === 404 && ($message === '' || $e->getPrevious() instanceof ModelNotFoundException || $e->getPrevious() instanceof RecordsNotFoundException)) {
            $message = 'Not found.';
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

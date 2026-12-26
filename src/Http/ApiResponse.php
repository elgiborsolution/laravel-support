<?php

namespace ElgiborSolution\Support\Http;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ecosystem JSON envelope: {status, message, data, errors}, plus `meta` on pages
 * and `code` on domain errors. `status` repeats the HTTP status (int); `message` is never null.
 *
 * The envelope is opt-in per app (config elgibor.responses.envelope). Packages keep their legacy
 * response next to it, byte-identical:
 *
 *   return ApiResponse::enabled() ? ApiResponse::created($tpl) : response()->json($tpl, 201);
 */
final class ApiResponse
{
    /** Does this app want the envelope (and envelope error rendering on package routes)? */
    public static function enabled(): bool
    {
        return (bool) config('elgibor.responses.envelope', false);
    }

    /** @param  array<string, string|string[]>  $headers */
    public static function success(mixed $data = null, ?string $message = null, int $status = 200, array $headers = []): JsonResponse
    {
        // Literal arrays (no merging) so OpenAPI generators (dedoc/scramble) infer the envelope per call site.
        return new JsonResponse([
            'status' => $status,
            'message' => $message ?? self::reason($status),
            'data' => $data,
            'errors' => null,
        ], $status, $headers);
    }

    /** @param  array<string, string|string[]>  $headers */
    public static function created(mixed $data = null, ?string $message = null, array $headers = []): JsonResponse
    {
        return self::success($data, $message, 201, $headers);
    }

    /**
     * One page of items; `data` is the item list, `meta` the page info.
     *
     * @param  LengthAwarePaginator<array-key, mixed>|Paginator<array-key, mixed>|CursorPaginator<array-key, mixed>|ResourceCollection  $page
     */
    public static function paginated(mixed $page, ?string $message = null): JsonResponse
    {
        $items = null;
        if ($page instanceof ResourceCollection) {
            $items = $page->collection->values()->all();
            $page = $page->resource;
        }

        $meta = match (true) {
            $page instanceof LengthAwarePaginator => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            $page instanceof Paginator => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'has_more' => $page->hasMorePages(),
            ],
            $page instanceof CursorPaginator => [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
            default => throw new InvalidArgumentException('ApiResponse::paginated() expects a paginator or a resource collection over one.'),
        };

        // Documented by Scramble\ApiResponseExtension (item type + meta per paginator kind).
        return new JsonResponse([
            'status' => 200,
            'message' => $message ?? self::reason(200),
            'data' => $items ?? array_values($page->items()),
            'errors' => null,
            'meta' => $meta,
        ], 200);
    }

    /**
     * @param  mixed  $errors  validation map (field => messages) or null
     * @param  string|null  $code  stable machine-readable error code (domain errors)
     * @param  array<string, string|string[]>  $headers
     */
    public static function error(string $message, int $status, mixed $errors = null, ?string $code = null, array $headers = []): JsonResponse
    {
        $body = [
            'status' => $status,
            'message' => $message,
            'data' => null,
            'errors' => $errors,
        ];
        if ($code !== null) {
            $body['code'] = $code;
        }

        return new JsonResponse($body, $status, $headers);
    }

    private static function reason(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Unknown status';
    }
}

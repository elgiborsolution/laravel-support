<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

class ApiResponseTest extends TestCase
{
    public function test_success_envelope(): void
    {
        $response = ApiResponse::success(['id' => 7], 'Saved');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status' => 200, 'message' => 'Saved', 'data' => ['id' => 7], 'errors' => null], $response->getData(true));
    }

    public function test_message_defaults_to_reason_phrase_and_created_is_201(): void
    {
        $response = ApiResponse::created(['id' => 1]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('Created', $response->getData(true)['message']);
        $this->assertSame('OK', ApiResponse::success()->getData(true)['message']);
        $this->assertSame('/items/1', ApiResponse::created(['id' => 1], null, ['Location' => '/items/1'])->headers->get('Location'));
    }

    public function test_envelope_is_opt_in(): void
    {
        $this->assertFalse(ApiResponse::enabled(), 'default off');
        config(['elgibor.responses.envelope' => true]);
        $this->assertTrue(ApiResponse::enabled());
    }

    public function test_envelope_bytes_are_pinned(): void
    {
        // 1.x compatibility: key order and encoding of the envelope never change.
        $this->assertSame('{"status":422,"message":"Bad.","data":null,"errors":{"a":["b"]},"code":"X"}', ApiResponse::error('Bad.', 422, ['a' => ['b']], 'X')->getContent());
    }

    public function test_resources_are_resolved_without_wrapping(): void
    {
        $resource = new class(['id' => 3, 'secret' => 'x']) extends JsonResource
        {
            public function toArray($request): array
            {
                return ['id' => $this->resource['id']];
            }
        };

        $this->assertSame(['id' => 3], ApiResponse::success($resource)->getData(true)['data']);
    }

    public function test_length_aware_page(): void
    {
        $page = new LengthAwarePaginator([['id' => 1], ['id' => 2]], 42, 2, 3);

        $this->assertSame([
            'status' => 200,
            'message' => 'OK',
            'data' => [['id' => 1], ['id' => 2]],
            'errors' => null,
            'meta' => ['current_page' => 3, 'per_page' => 2, 'total' => 42, 'last_page' => 21],
        ], ApiResponse::paginated($page)->getData(true));
    }

    public function test_simple_and_cursor_pages(): void
    {
        $simple = ApiResponse::paginated(new Paginator([['id' => 1], ['id' => 2], ['id' => 3]], 2, 1))->getData(true);
        $this->assertSame(['current_page' => 1, 'per_page' => 2, 'has_more' => true], $simple['meta']);
        $this->assertCount(2, $simple['data']);

        $cursor = ApiResponse::paginated(new CursorPaginator([['id' => 1]], 5))->getData(true);
        $this->assertSame(['per_page' => 5, 'next_cursor' => null, 'prev_cursor' => null], $cursor['meta']);
    }

    public function test_resource_collection_page(): void
    {
        $item = new class(null) extends JsonResource
        {
            public function toArray($request): array
            {
                return ['n' => $this->resource['n'] * 10];
            }
        };
        $page = new LengthAwarePaginator([['n' => 1], ['n' => 2]], 2, 15, 1);

        $body = ApiResponse::paginated($item::collection($page))->getData(true);

        $this->assertSame([['n' => 10], ['n' => 20]], $body['data']);
        $this->assertSame(2, $body['meta']['total']);
    }

    public function test_error_envelope_with_code_and_headers(): void
    {
        $response = ApiResponse::error('Period is locked.', 409, null, 'ACCOUNTING_PERIOD_LOCKED', ['Retry-After' => '5']);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('5', $response->headers->get('Retry-After'));
        $this->assertSame([
            'status' => 409,
            'message' => 'Period is locked.',
            'data' => null,
            'errors' => null,
            'code' => 'ACCOUNTING_PERIOD_LOCKED',
        ], $response->getData(true));
    }
}

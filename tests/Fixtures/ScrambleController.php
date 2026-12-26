<?php

namespace ElgiborSolution\Support\Tests\Fixtures;

use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/** Dual-shape endpoints in the pattern every package uses; documented by tests/ScrambleTest.php. */
final class ScrambleController
{
    public function show(): JsonResponse
    {
        $widget = ['id' => 1, 'name' => 'Bolt'];

        return ApiResponse::enabled() ? ApiResponse::success($widget) : response()->json(['data' => $widget]);
    }

    public function store(): JsonResponse
    {
        return ApiResponse::enabled() ? ApiResponse::created(['id' => 2], 'Widget created') : response()->json(['id' => 2], 201);
    }

    public function index(): JsonResponse
    {
        $page = Widget::query()->paginate(20);

        return ApiResponse::enabled() ? ApiResponse::paginated($page) : response()->json($page);
    }

    public function simple(): JsonResponse
    {
        return ApiResponse::paginated(Widget::query()->simplePaginate(20));
    }

    public function cursor(): JsonResponse
    {
        return ApiResponse::paginated(Widget::query()->cursorPaginate(20));
    }

    public function conflict(): JsonResponse
    {
        return ApiResponse::enabled() ? ApiResponse::error('Only drafts can be published', 422) : response()->json(['error' => 'Only drafts can be published'], 422);
    }

    public function locked(): JsonResponse
    {
        return ApiResponse::error('Period 2026-11 is locked.', 409, null, 'PERIOD_LOCKED');
    }

    public function resources(): JsonResponse
    {
        return ApiResponse::paginated(WidgetResource::collection(Widget::query()->paginate(20)));
    }

    public function maybeCoded(): JsonResponse
    {
        return ApiResponse::error('Rejected', 409, null, request()->boolean('coded') ? 'REJECTED' : null);
    }
}

/** @mixin Widget */
final class WidgetResource extends JsonResource
{
    /** @return array{id: int, label: string} */
    public function toArray($request): array
    {
        return ['id' => $this->id, 'label' => (string) $this->name];
    }
}

final class Widget extends Model
{
    protected $table = 'widgets';
}

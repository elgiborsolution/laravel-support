<?php

namespace ElgiborSolution\Support\Scramble;

use Dedoc\Scramble\Infer\Extensions\Event\StaticMethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\StaticMethodReturnTypeExtension;
use Dedoc\Scramble\Support\Type\ArrayItemType_;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\BooleanType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\IntegerType;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\Literal\LiteralIntegerType;
use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\NullType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\StringType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Dedoc\Scramble\Support\TypeManagers\ResourceCollectionTypeManager;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Teaches dedoc/scramble the exact envelope of every ApiResponse call: success()/created() (`data` = type of the
 * argument), paginated() (`data` = list of the paginated item type, `meta` = page info of that paginator kind) and
 * error() (`code` only when one is passed). Needed because Scramble never analyzes the source of vendor classes
 * (it would only see the `JsonResponse` return type).
 * Registered by SupportServiceProvider only when Scramble is installed; inert at runtime.
 *
 * @internal
 */
final class ApiResponseExtension implements StaticMethodReturnTypeExtension
{
    public function shouldHandle(string $name): bool
    {
        return $name === ApiResponse::class;
    }

    public function getStaticMethodReturnType(StaticMethodCallEvent $event): ?Type
    {
        return match ($event->getName()) {
            'success' => $this->success($event, $event->getArg('status', 2, new LiteralIntegerType(200))),
            'created' => $this->success($event, new LiteralIntegerType(201)),
            'paginated' => $this->paginated($event),
            'error' => $this->error($event),
            default => null,
        };
    }

    private function success(StaticMethodCallEvent $event, Type $status): ?Type
    {
        if (! $status instanceof LiteralIntegerType) {
            return null;
        }

        return $this->response($status, [
            new ArrayItemType_('status', $status),
            new ArrayItemType_('message', $this->message($event->getArg('message', 1, new NullType), $status->value)),
            new ArrayItemType_('data', $event->getArg('data', 0, new NullType)),
            new ArrayItemType_('errors', new NullType),
        ]);
    }

    /** The message argument, or the HTTP reason phrase ApiResponse uses when it is omitted/null. */
    private function message(Type $message, int $status): Type
    {
        return match (true) {
            $message instanceof NullType => new LiteralStringType(Response::$statusTexts[$status] ?? 'Unknown status'),
            $message instanceof LiteralStringType => $message,
            default => new StringType,
        };
    }

    /** @param  list<ArrayItemType_>  $items */
    private function response(LiteralIntegerType $status, array $items): Generic
    {
        return new Generic(JsonResponse::class, [new KeyedArrayType($items), $status, new KeyedArrayType([])]);
    }

    private function error(StaticMethodCallEvent $event): ?Type
    {
        $status = $event->getArg('status', 1);
        if (! $status instanceof LiteralIntegerType) {
            return null;
        }

        $items = [
            new ArrayItemType_('status', $status),
            new ArrayItemType_('message', $this->message($event->getArg('message', 0, new StringType), $status->value)),
            new ArrayItemType_('data', new NullType),
            new ArrayItemType_('errors', $event->getArg('errors', 2, new NullType)),
        ];
        $code = $event->getArg('code', 3, new NullType);
        if (! $code instanceof NullType) {
            // ApiResponse omits `code` when it is null, so a nullable argument makes the key optional, never null.
            $nullable = $code instanceof Union && array_filter($code->types, fn (Type $t) => $t instanceof NullType) !== [];
            $items[] = new ArrayItemType_('code', $nullable ? Union::wrap(array_values(array_filter($code->types, fn (Type $t) => ! $t instanceof NullType))) : $code, $nullable);
        }

        return $this->response($status, $items);
    }

    private function paginated(StaticMethodCallEvent $event): ?Type
    {
        $page = $event->getArg('page', 0);
        if (! $page instanceof ObjectType) {
            return null;
        }

        $items = null;
        if ($page->isInstanceOf(ResourceCollection::class)) {
            $items = ResourceCollectionTypeManager::make($page)->getCollectedType();
            $page = $page instanceof Generic ? ($page->templateTypes[0] ?? null) : null;
        } elseif ($page instanceof Generic) {
            // Inferred paginators carry [TKey, TValue]; annotated ones may carry only [TValue].
            $items = $page->templateTypes[1] ?? $page->templateTypes[0] ?? null;
        }

        if (! $items instanceof ObjectType || ! $page instanceof ObjectType || ($meta = $this->meta($page)) === null) {
            return null;
        }

        return $this->response($status = new LiteralIntegerType(200), [
            new ArrayItemType_('status', $status),
            new ArrayItemType_('message', $this->message($event->getArg('message', 1, new NullType), 200)),
            new ArrayItemType_('data', new ArrayType($items)),
            new ArrayItemType_('errors', new NullType),
            new ArrayItemType_('meta', $meta),
        ]);
    }

    private function meta(ObjectType $page): ?KeyedArrayType
    {
        $int = fn (string $key) => new ArrayItemType_($key, new IntegerType);
        $cursor = fn (string $key) => new ArrayItemType_($key, new Union([new StringType, new NullType]));

        return match (true) {
            $page->isInstanceOf(LengthAwarePaginator::class) => new KeyedArrayType([$int('current_page'), $int('per_page'), $int('total'), $int('last_page')]),
            $page->isInstanceOf(Paginator::class) => new KeyedArrayType([$int('current_page'), $int('per_page'), new ArrayItemType_('has_more', new BooleanType)]),
            $page->isInstanceOf(CursorPaginator::class) => new KeyedArrayType([$int('per_page'), $cursor('next_cursor'), $cursor('prev_cursor')]),
            default => null,
        };
    }
}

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

/**
 * Teaches dedoc/scramble the exact envelope of ApiResponse::paginated() (`data` = list of the paginated item
 * type, `meta` = page info of that paginator kind) and ApiResponse::error() (`code` only when one is passed).
 * success()/created() are inferred from their source.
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
            'paginated' => $this->paginated($event),
            'error' => $this->error($event),
            default => null,
        };
    }

    private function error(StaticMethodCallEvent $event): ?Type
    {
        $status = $event->getArg('status', 1);
        if (! $status instanceof LiteralIntegerType) {
            return null;
        }

        $items = [
            new ArrayItemType_('status', $status),
            new ArrayItemType_('message', $event->getArg('message', 0, new StringType)),
            new ArrayItemType_('data', new NullType),
            new ArrayItemType_('errors', $event->getArg('errors', 2, new NullType)),
        ];
        $code = $event->getArg('code', 3, new NullType);
        if (! $code instanceof NullType) {
            $items[] = new ArrayItemType_('code', $code);
        }

        return new Generic(JsonResponse::class, [new KeyedArrayType($items), $status, new KeyedArrayType([])]);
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

        $message = $event->getArg('message', 1, new LiteralStringType('OK'));

        return new Generic(JsonResponse::class, [
            new KeyedArrayType([
                new ArrayItemType_('status', new LiteralIntegerType(200)),
                new ArrayItemType_('message', $message instanceof NullType ? new LiteralStringType('OK') : $message),
                new ArrayItemType_('data', new ArrayType($items)),
                new ArrayItemType_('errors', new NullType),
                new ArrayItemType_('meta', $meta),
            ]),
            new LiteralIntegerType(200),
            new KeyedArrayType([]),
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

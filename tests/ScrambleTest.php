<?php

namespace ElgiborSolution\Support\Tests;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\ScrambleServiceProvider;
use ElgiborSolution\Support\Tests\Fixtures\ScrambleController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** dedoc/scramble must document both shapes of `enabled() ? ApiResponse::x() : response()->json()`. */
class ScrambleTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ScrambleServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set(['database.default' => 'testing', 'scramble.api_path' => ['include' => []]]);
    }

    /** @return array<string, mixed> responses of each operation, keyed "METHOD /path" */
    private function spec(): array
    {
        Schema::create('widgets', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Route::get('w/{id}', [ScrambleController::class, 'show']);
        Route::post('w', [ScrambleController::class, 'store']);
        Route::get('w', [ScrambleController::class, 'index']);
        Route::get('simple', [ScrambleController::class, 'simple']);
        Route::get('cursor', [ScrambleController::class, 'cursor']);
        Route::post('conflict', [ScrambleController::class, 'conflict']);
        Route::post('locked', [ScrambleController::class, 'locked']);
        Route::get('resources', [ScrambleController::class, 'resources']);
        Route::post('maybe', [ScrambleController::class, 'maybeCoded']);
        Scramble::configure()->routes(fn (RoutingRoute $r) => $r->getControllerClass() === ScrambleController::class);

        $spec = json_decode(json_encode(app(Generator::class)()), true);
        $out = [];
        foreach ($spec['paths'] as $path => $ops) {
            foreach ($ops as $method => $op) {
                $out[strtoupper($method).' '.$path] = $op['responses'];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function variants(array $response): array
    {
        $schema = $response['content']['application/json']['schema'];

        return $schema['anyOf'] ?? [$schema];
    }

    public function test_success_and_created_document_the_envelope_next_to_the_legacy_body(): void
    {
        $spec = $this->spec();

        [$envelope, $legacy] = self::variants($spec['GET /w/{id}']['200']);
        $this->assertSame(['status', 'message', 'data', 'errors'], $envelope['required']);
        $this->assertSame(200, $envelope['properties']['status']['const'] ?? null);
        $this->assertSame(['id', 'name'], $envelope['properties']['data']['required']);
        $this->assertSame(['data'], $legacy['required']);

        [$envelope] = self::variants($spec['POST /w']['201']);
        $this->assertSame(201, $envelope['properties']['status']['const'] ?? null);
        $this->assertSame('Widget created', $envelope['properties']['message']['const'] ?? null);
        $this->assertSame(['id'], $envelope['properties']['data']['required']);

        [$envelope, $legacy] = self::variants($spec['POST /conflict']['422']);
        $this->assertSame(['status', 'message', 'data', 'errors'], $envelope['required'], 'no code unless one is passed');
        $this->assertSame(422, $envelope['properties']['status']['const'] ?? null);
        $this->assertSame(['type' => 'null'], $envelope['properties']['data']);
        $this->assertSame(['error'], $legacy['required']);

        [$domain] = self::variants($spec['POST /locked']['409']);
        $this->assertSame(['status', 'message', 'data', 'errors', 'code'], $domain['required']);
        $this->assertSame('PERIOD_LOCKED', $domain['properties']['code']['const'] ?? null);

        [$maybe] = self::variants($spec['POST /maybe']['409']);
        $this->assertSame(['status', 'message', 'data', 'errors'], $maybe['required'], 'a nullable code is optional: the key is omitted when null');
        $this->assertSame('REJECTED', $maybe['properties']['code']['const'] ?? null);
    }

    public function test_paginated_documents_item_type_and_meta_per_paginator_kind(): void
    {
        $spec = $this->spec();

        [$envelope, $legacy] = self::variants($spec['GET /w']['200']);
        $this->assertSame(['status', 'message', 'data', 'errors', 'meta'], $envelope['required']);
        $this->assertSame('array', $envelope['properties']['data']['type']);
        $this->assertSame($legacy['properties']['data']['items'], $envelope['properties']['data']['items'], 'same item schema as the legacy paginator');
        $this->assertSame(['current_page', 'per_page', 'total', 'last_page'], $envelope['properties']['meta']['required']);
        $this->assertSame('integer', $envelope['properties']['meta']['properties']['total']['type']);

        [$simple] = self::variants($spec['GET /simple']['200']);
        $this->assertSame(['current_page', 'per_page', 'has_more'], $simple['properties']['meta']['required']);
        $this->assertSame('boolean', $simple['properties']['meta']['properties']['has_more']['type']);

        [$cursor] = self::variants($spec['GET /cursor']['200']);
        $this->assertSame(['per_page', 'next_cursor', 'prev_cursor'], $cursor['properties']['meta']['required']);

        [$resources] = self::variants($spec['GET /resources']['200']);
        $this->assertSame('#/components/schemas/WidgetResource', $resources['properties']['data']['items']['$ref'] ?? null, 'items come from the resource, not the model');
        $this->assertSame(['current_page', 'per_page', 'total', 'last_page'], $resources['properties']['meta']['required']);
    }
}

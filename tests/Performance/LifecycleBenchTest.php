<?php

namespace ElgiborSolution\Support\Tests\Performance;

use ElgiborSolution\Support\Lifecycle\Lifecycle;
use ElgiborSolution\Support\Tests\Fixtures\LifecycleItem;
use ElgiborSolution\Support\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;

/** vendor/bin/phpunit --group performance. Prints transitions per second (lock + update + history, own transaction). */
#[Group('performance')]
class LifecycleBenchTest extends TestCase
{
    use DatabaseMigrations;

    public function test_transitions_per_second(): void
    {
        Schema::create('lc_items', function ($table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->string('status', 32)->nullable();
            $table->string('name')->default('');
            $table->timestamps();
        });
        $item = LifecycleItem::create(['status' => 'active', 'tenant_id' => 't1']);
        $n = 1000;

        $started = hrtime(true);
        Lifecycle::asSystem(function () use ($item, $n) {
            for ($i = 0; $i < $n / 2; $i++) {
                $item->transition('Idle', reason: 'bench')->transition('Activate');
            }
        });
        $seconds = (hrtime(true) - $started) / 1e9;

        fwrite(STDERR, sprintf("\n[%s] lifecycle: %d transitions in %.3f s = %d transitions/s\n", DB::getDriverName(), $n, $seconds, $n / $seconds));
        $this->assertSame($n, $item->lifecycleHistory()->count());
    }
}

<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Lifecycle\LifecycleHistory;
use ElgiborSolution\Support\Tests\Fixtures\LifecycleItem;
use ElgiborSolution\Support\Tests\Support\SequenceWorkers;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;

/** Real MySQL / PostgreSQL only: 8 processes, 8 connections, one row. */
class LifecycleConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        if (! getenv('SUPPORT_TEST_DATABASE')) {
            $this->markTestSkipped('Requires an isolated MySQL/PostgreSQL database via SUPPORT_TEST_DATABASE.');
        }
        parent::setUp();
        Schema::create('lc_items', function ($table) {
            $table->id();
            $table->string('tenant_id', 64)->default('');
            $table->string('status', 32)->nullable();
            $table->string('name')->default('');
            $table->timestamps();
        });
    }

    public function test_eight_workers_racing_the_same_transition_exactly_one_wins(): void
    {
        $item = LifecycleItem::create(['status' => 'active', 'tenant_id' => 't1']);

        $run = SequenceWorkers::run(array_fill(0, 8, 1), env: ['LIFECYCLE_ITEM' => (string) $item->id, 'LIFECYCLE_MODE' => 'once'], script: 'lifecycle-worker.php');

        $won = array_merge(...array_column($run['workers'], 'committed'));
        $refused = array_merge(...array_column($run['workers'], 'rolled_back'));
        $this->assertSame(['Idle'], $won);
        $this->assertSame(array_fill(0, 7, 'LIFECYCLE_TRANSITION_NOT_ALLOWED'), $refused);
        $this->assertSame('idle', $item->fresh()->status);
        $this->assertSame(1, LifecycleHistory::count());
    }

    public function test_concurrent_toggling_never_loses_an_update(): void
    {
        $item = LifecycleItem::create(['status' => 'active', 'tenant_id' => 't1']);

        $run = SequenceWorkers::run(array_fill(0, 8, 40), env: ['LIFECYCLE_ITEM' => (string) $item->id, 'LIFECYCLE_MODE' => 'toggle'], script: 'lifecycle-worker.php');

        $done = array_merge(...array_column($run['workers'], 'committed'));
        $history = $item->lifecycleHistory()->get();
        $this->assertCount(count($done), $history, 'every successful call wrote exactly one history row');
        $this->assertGreaterThan(20, count($history));

        // The history is one unbroken chain: each transition starts where the previous one ended.
        $state = 'active';
        foreach ($history as $row) {
            $this->assertSame($state, $row->from_state, "broken chain at history #{$row->id}");
            $this->assertSame($row->from_state === 'active' ? 'idle' : 'active', $row->to_state);
            $state = $row->to_state;
        }
        $this->assertSame($state, $item->fresh()->status);
    }
}

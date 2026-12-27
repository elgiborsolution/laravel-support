<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Tests\Support\SequenceWorkers;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Real MySQL / PostgreSQL only (CI "Full suite + concurrency" job): 8 processes, 8 connections. */
class SequenceConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        if (! getenv('SUPPORT_TEST_DATABASE')) {
            $this->markTestSkipped('Requires an isolated MySQL/PostgreSQL database via SUPPORT_TEST_DATABASE.');
        }
        parent::setUp();
        Schema::create('seq_issued', function ($table) {
            $table->string('number')->unique();
            $table->unsignedInteger('pid');
        });
    }

    public function test_eight_workers_take_500_numbers_without_duplicates_or_gaps(): void
    {
        // 8 workers commit 500 between them; worker 0 rolls back every 4th attempt after taking a number.
        $counts = [64, 62, 62, 62, 62, 62, 63, 63];
        $run = SequenceWorkers::run($counts, [4]);

        $committed = array_merge(...array_column($run['workers'], 'committed'));
        $rolledBack = $run['workers'][0]['rolled_back'];
        $expected = array_map(fn ($n) => sprintf('RACE/2026/%04d', $n), range(1, 500));

        $this->assertCount(500, $committed);
        $this->assertCount(500, array_unique($committed), 'duplicate numbers');
        $this->assertEqualsCanonicalizing($expected, $committed, 'gaps or numbers out of range');
        $this->assertEqualsCanonicalizing($expected, DB::table('seq_issued')->pluck('number')->all());
        $this->assertSame(500, (int) DB::table('elgibor_sequences')->where('key', 'RACE/2026/{SEQ}')->value('last_value'));

        // 500 + R attempts each took a number, yet no number (rolled back or not) is above 500: every rolled-back
        // number was released and reissued. Without the release the counter would end at 500 + R.
        $this->assertGreaterThanOrEqual(15, count($rolledBack));
        $all = array_map(fn ($n) => (int) substr($n, -4), array_merge($committed, $rolledBack));
        $this->assertSame(500, max($all));
        $this->assertCount(500 + count($rolledBack), $all);
    }
}

<?php

namespace ElgiborSolution\Support\Tests;

use ElgiborSolution\Support\Numbering\Sequence;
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

    public function test_eight_workers_take_the_first_number_of_the_same_new_keys_without_deadlock(): void
    {
        // No retries: a deadlock (MySQL 1213 / PostgreSQL 40P01) fails a worker and so the test.
        $run = SequenceWorkers::run(array_fill(0, 8, 100), record: false, env: ['SUPPORT_WORKER_ATTEMPTS' => '1', 'SUPPORT_WORKER_FRESH' => '1']);

        $committed = array_merge(...array_column($run['workers'], 'committed'));
        $this->assertCount(800, array_unique($committed));
        $this->assertSame(100, DB::table('elgibor_sequences')->where('key', 'like', 'NEW/%')->count());
        $this->assertSame(0, DB::table('elgibor_sequences')->where('key', 'like', 'NEW/%')->where('last_value', '<>', 8)->count());
    }

    public function test_a_held_counter_does_not_block_other_tenants_or_keys(): void
    {
        config(['database.connections.other' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('other');
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $other->statement($mysql ? 'set session innodb_lock_wait_timeout = 1' : "set lock_timeout = '1s'");
        $date = \Carbon\CarbonImmutable::parse('2026-12-27');
        Sequence::seed('HELD/{SEQ}', 5, tenant: 'tenant-b', date: $date); // an existing neighbour row

        DB::beginTransaction();
        try {
            // Held: tenant-a's first number (insert path) and tenant-b's existing counter.
            $this->assertSame('HELD/0001', Sequence::next('HELD/{SEQ}', tenant: 'tenant-a', date: $date));
            $this->assertSame('HELD/0006', Sequence::next('HELD/{SEQ}', tenant: 'tenant-b', date: $date));

            // Another connection: neighbouring tenants' and keys' first numbers must not wait (1 s timeout = blocked).
            $numbers = $other->transaction(fn () => [
                Sequence::next('HELD/{SEQ}', tenant: 'tenant-a0', date: $date, connection: 'other'), // between a and b
                Sequence::next('HELD/{SEQ}', tenant: 'tenant-c', date: $date, connection: 'other'),
                Sequence::next('HELD/{SEQ}', tenant: '', date: $date, connection: 'other'),
                Sequence::next('HELD2/{SEQ}', tenant: 'tenant-a', date: $date, connection: 'other'),
            ]);
        } finally {
            DB::rollBack();
            DB::purge('other');
        }
        $this->assertSame(['HELD/0001', 'HELD/0001', 'HELD/0001', 'HELD2/0001'], $numbers);
    }
}

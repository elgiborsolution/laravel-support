<?php

namespace ElgiborSolution\Support\Tests\Performance;

use Carbon\CarbonImmutable;
use ElgiborSolution\Support\Numbering\Sequence;
use ElgiborSolution\Support\Tests\Support\SequenceWorkers;
use ElgiborSolution\Support\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/** vendor/bin/phpunit --group performance (excluded from the default run). Prints numbers per second. */
#[Group('performance')]
class SequenceBenchTest extends TestCase
{
    use DatabaseMigrations;

    private function report(string $label, int $numbers, float $seconds): void
    {
        fwrite(STDERR, sprintf("\n[%s] %s: %d numbers in %.3f s = %d numbers/s\n", DB::getDriverName(), $label, $numbers, $seconds, $numbers / $seconds));
    }

    public function test_single_worker(): void
    {
        $date = CarbonImmutable::parse('2026-12-27');
        DB::transaction(fn () => Sequence::next('BENCH/{YEAR}/{SEQ}', date: $date)); // warm-up: row exists
        $n = 2000;
        $started = hrtime(true);
        for ($i = 0; $i < $n; $i++) {
            DB::transaction(fn () => Sequence::next('BENCH/{YEAR}/{SEQ}', date: $date)); // one transaction per document
        }
        $this->report('single worker, one transaction per number', $n, (hrtime(true) - $started) / 1e9);

        $started = hrtime(true);
        DB::transaction(function () use ($n, $date) {
            for ($i = 0; $i < $n; $i++) {
                Sequence::next('BENCH/{YEAR}/{SEQ}', date: $date);
            }
        });
        $this->report('single worker, one transaction (statement cost only)', $n, (hrtime(true) - $started) / 1e9);
        $this->assertSame(2 * $n + 1, (int) DB::table('elgibor_sequences')->value('last_value'));
    }

    public function test_contended_eight_workers_one_key(): void
    {
        if (! getenv('SUPPORT_TEST_DATABASE')) {
            $this->markTestSkipped('Requires SUPPORT_TEST_DATABASE (MySQL/PostgreSQL).');
        }
        $run = SequenceWorkers::run(array_fill(0, 8, 500), record: false);
        $this->report('contended, 8 workers on one key', 4000, $run['seconds']);
        $this->assertSame(4000, (int) DB::table('elgibor_sequences')->value('last_value'));
    }
}

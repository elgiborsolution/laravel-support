<?php

// One worker process with its own DB connection (tests/Support/SequenceWorkers.php starts them).
// argv: <numbers to commit> <roll back every Nth attempt, 0 = never> <record: 1 = insert each number into seq_issued>
// env: SUPPORT_WORKER_ATTEMPTS (transaction attempts, default 5; 1 = a deadlock fails the worker),
//      SUPPORT_WORKER_FRESH=1 (attempt n takes the first number of key NEW/n: every worker races on each new key)
require dirname(__DIR__, 2).'/vendor/autoload.php';

use ElgiborSolution\Support\Numbering\Sequence;
use ElgiborSolution\Support\Tests\TestCase;
use Illuminate\Support\Facades\DB;

if (! getenv('SUPPORT_TEST_DATABASE')) {
    throw new RuntimeException('Worker requires an isolated real test database.');
}

final class SequenceWorker extends TestCase
{
    public function boot(): void
    {
        parent::setUp();
    }

    public function placeholder(): void {}
}

// Own bootstrap cache files: parallel workers must not rewrite the same testbench cache.
foreach (['APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE'] as $variable) {
    $path = 'bootstrap/cache/support-worker-'.getmypid().'-'.$variable.'.php';
    putenv("$variable=$path");
    $_ENV[$variable] = $path;
    register_shutdown_function(fn () => @unlink(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/'.$path));
}
(new SequenceWorker('placeholder'))->boot();

[, $count, $rollbackEvery, $record] = array_map('intval', $argv);
$format = 'RACE/{YEAR}/{SEQ:4}';
$attempts = (int) (getenv('SUPPORT_WORKER_ATTEMPTS') ?: 5);
$fresh = (bool) getenv('SUPPORT_WORKER_FRESH');
$date = Carbon\CarbonImmutable::parse('2026-12-27');
DB::connection()->getPdo(); // connect before the barrier

touch(getenv('SUPPORT_WORKER_READY'));
while (! is_file(getenv('SUPPORT_WORKER_GO'))) {
    usleep(1000);
    clearstatcache();
}

$committed = [];
$rolledBack = [];
$started = hrtime(true);
for ($attempt = 1; count($committed) < $count; $attempt++) {
    $rollback = $rollbackEvery > 0 && $attempt % $rollbackEvery === 0;
    try {
        // attempts: Laravel retries the whole transaction on a deadlock / serialization failure.
        $number = DB::transaction(function () use ($format, $date, $record, $rollback, $fresh, $attempt) {
            $number = $fresh
                ? Sequence::next('NEW/{K}/{SEQ}', date: $date, tokens: ['K' => (string) $attempt])
                : Sequence::next($format, date: $date);
            if ($record) {
                DB::table('seq_issued')->insert(['number' => $number, 'pid' => getmypid()]);
            }
            if ($rollback) {
                throw new DomainException($number);
            }

            return $number;
        }, $attempts);
        $committed[] = $number;
    } catch (DomainException $e) {
        $rolledBack[] = $e->getMessage();
    }
}

echo json_encode(['committed' => $committed, 'rolled_back' => $rolledBack, 'seconds' => (hrtime(true) - $started) / 1e9]);

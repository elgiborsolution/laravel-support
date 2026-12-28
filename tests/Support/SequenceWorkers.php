<?php

namespace ElgiborSolution\Support\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

final class SequenceWorkers
{
    /**
     * Start one PHP process per entry of $counts (each its own DB connection), release them together, wait.
     *
     * @param  list<int>  $counts  numbers each worker commits
     * @param  list<int>  $rollbackEvery  per worker: roll back every Nth attempt (0 = never)
     * @param  array<string, string>  $env  extra worker env (SUPPORT_WORKER_ATTEMPTS, SUPPORT_WORKER_FRESH)
     * @param  string  $script  worker script in this directory (same argv/env/barrier contract)
     * @return array{workers: list<array{committed: list<string>, rolled_back: list<string>, seconds: float}>, seconds: float}
     */
    public static function run(array $counts, array $rollbackEvery = [], bool $record = true, array $env = [], string $script = 'sequence-worker.php'): array
    {
        $dir = sys_get_temp_dir().'/support-seq-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $go = "$dir/go";
        $workers = [];
        try {
            foreach ($counts as $i => $count) {
                $worker = new Process(
                    [PHP_BINARY, __DIR__.'/'.$script, (string) $count, (string) ($rollbackEvery[$i] ?? 0), $record ? '1' : '0'],
                    env: ['SUPPORT_WORKER_READY' => "$dir/ready-$i", 'SUPPORT_WORKER_GO' => $go] + $env,
                );
                $worker->setTimeout(120);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 60;
            foreach ($workers as $i => $worker) {
                while (! is_file("$dir/ready-$i")) {
                    if (! $worker->isRunning() || microtime(true) > $deadline) {
                        throw new RuntimeException('Sequence worker did not become ready: '.$worker->getErrorOutput().$worker->getOutput());
                    }
                    usleep(10000);
                    clearstatcache();
                }
            }
            $started = hrtime(true);
            touch($go);
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                if (! $worker->isSuccessful()) {
                    throw new RuntimeException($worker->getErrorOutput().$worker->getOutput());
                }
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return ['workers' => $results, 'seconds' => (hrtime(true) - $started) / 1e9];
        } finally {
            foreach ($workers as $worker) {
                $worker->stop(0);
            }
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }
}

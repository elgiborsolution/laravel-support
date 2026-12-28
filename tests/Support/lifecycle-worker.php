<?php

// One lifecycle worker process with its own DB connection (started by SequenceWorkers::run(..., script: 'lifecycle-worker.php')).
// argv: <attempts>. env: LIFECYCLE_ITEM (row id), LIFECYCLE_MODE=once (try Idle once) | toggle (alternate Idle/Activate).
// The model is loaded before the barrier, so every worker starts from the same stale in-memory status.
require dirname(__DIR__, 2).'/vendor/autoload.php';

use ElgiborSolution\Support\Lifecycle\Lifecycle;
use ElgiborSolution\Support\Lifecycle\LifecycleException;
use ElgiborSolution\Support\Tests\Fixtures\LifecycleItem;
use ElgiborSolution\Support\Tests\TestCase;

if (! getenv('SUPPORT_TEST_DATABASE')) {
    throw new RuntimeException('Worker requires an isolated real test database.');
}

final class LifecycleWorker extends TestCase
{
    public function boot(): void
    {
        parent::setUp();
    }

    public function placeholder(): void {}
}

foreach (['APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE'] as $variable) {
    $path = 'bootstrap/cache/support-worker-'.getmypid().'-'.$variable.'.php';
    putenv("$variable=$path");
    $_ENV[$variable] = $path;
    register_shutdown_function(fn () => @unlink(dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/'.$path));
}
(new LifecycleWorker('placeholder'))->boot();

$attempts = (int) $argv[1];
$item = LifecycleItem::findOrFail((int) getenv('LIFECYCLE_ITEM'));
$toggle = getenv('LIFECYCLE_MODE') === 'toggle';

touch(getenv('SUPPORT_WORKER_READY'));
while (! is_file(getenv('SUPPORT_WORKER_GO'))) {
    usleep(1000);
    clearstatcache();
}

$done = [];
$refused = [];
$started = hrtime(true);
for ($i = 0; $i < $attempts; $i++) {
    // toggle: guess from the (possibly stale) in-memory status; the lock decides.
    $action = $toggle && $item->status === 'idle' ? 'Activate' : 'Idle';
    try {
        Lifecycle::asSystem(fn () => $item->transition($action, reason: 'race'));
        $done[] = $action;
    } catch (LifecycleException $e) {
        $refused[] = $e->errorCode();
        $item->status = $action === 'Idle' ? 'idle' : 'active'; // someone else got there: guess the other action next
    }
}

echo json_encode(['committed' => $done, 'rolled_back' => $refused, 'seconds' => (hrtime(true) - $started) / 1e9]);

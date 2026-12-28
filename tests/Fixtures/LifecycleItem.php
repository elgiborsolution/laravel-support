<?php

namespace ElgiborSolution\Support\Tests\Fixtures;

use ElgiborSolution\Support\Lifecycle\HasLifecycle;
use ElgiborSolution\Support\Lifecycle\Lifecycle;
use Illuminate\Database\Eloquent\Model;

/** The spec's salesman lifecycle (table lc_items, created by the lifecycle tests). */
class LifecycleItem extends Model
{
    use HasLifecycle;

    protected $table = 'lc_items';

    protected $guarded = [];

    public function lifecycle(): Lifecycle
    {
        return Lifecycle::make('status', permissions: 'DataSales.Salesmen', initial: 'active')
            ->transition('Idle', from: ['active'], to: 'idle', reasonRequired: true)
            ->transition('Activate', from: ['idle'], to: 'active')
            ->transition('Resign', from: ['active', 'idle'], to: 'resigned', reasonRequired: true);
    }
}

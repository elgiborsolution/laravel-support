<?php

namespace ElgiborSolution\Support\Tests\Fixtures;

use Illuminate\Database\Eloquent\SoftDeletes;

class SoftLifecycleItem extends LifecycleItem
{
    use SoftDeletes;
}

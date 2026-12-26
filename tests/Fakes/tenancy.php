<?php

// Stand-in for stancl/tenancy's helper; tests set FakeTenancy::$tenant to "initialize" a tenant.

use ElgiborSolution\Support\Tests\Fakes\FakeTenancy;

if (! function_exists('tenancy')) {
    function tenancy(): FakeTenancy
    {
        return FakeTenancy::instance();
    }
}

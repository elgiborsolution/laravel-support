<?php

namespace ElgiborSolution\Support\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;

/** Permissions are checked through can(); the tests' Gate::before reads $permissions (like laravel-auth). */
class LifecycleUser extends User
{
    protected $table = 'lc_users';

    protected $guarded = [];

    /** @var list<string> */
    public array $permissions = [];

    /** @param list<string> $permissions */
    public static function holding(array $permissions, ?string $tenant = null, int $id = 7): self
    {
        $user = new self(['id' => $id, 'tenant_id' => $tenant]);
        $user->exists = true;
        $user->permissions = $permissions;

        return $user;
    }
}

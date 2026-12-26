<?php

namespace ElgiborSolution\Support\Tests\Fakes;

final class FakeTenancy
{
    public bool $initialized = false;

    public ?object $tenant = null;

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    public static function initialize(?string $key): void
    {
        $tenancy = self::instance();
        $tenancy->initialized = $key !== null;
        $tenancy->tenant = $key === null ? null : new class($key)
        {
            public function __construct(private string $key)
            {
            }

            public function getTenantKey(): string
            {
                return $this->key;
            }
        };
    }
}

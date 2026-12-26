<?php

namespace ElgiborSolution\Support\Tests;

use DateTimeImmutable;
use ElgiborSolution\Support\Payments\DerivesIdempotencyKey;
use ElgiborSolution\Support\Payments\PaymentReceived;

class PaymentReceivedTest extends TestCase
{
    private function payment(string $reference, ?string $tenant): PaymentReceived
    {
        return new class($reference, $tenant) implements PaymentReceived
        {
            use DerivesIdempotencyKey;

            public function __construct(private string $ref, private ?string $tenantKey)
            {
            }

            public function provider(): string
            {
                return 'bri';
            }

            public function channel(): string
            {
                return 'va';
            }

            public function reference(): string
            {
                return $this->ref;
            }

            public function amount(): string
            {
                return '150000.00';
            }

            public function currency(): string
            {
                return 'IDR';
            }

            public function paidAt(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-26 10:00:00');
            }

            public function tenant(): ?string
            {
                return $this->tenantKey;
            }

            public function raw(): array
            {
                return [];
            }
        };
    }

    public function test_idempotency_key_format(): void
    {
        $this->assertSame('bri:va:-:12345678901:PR-1', $this->payment('12345678901:PR-1', null)->idempotencyKey());
        $this->assertSame('bri:va:t1:PR-1', $this->payment('PR-1', 't1')->idempotencyKey());
    }

    public function test_long_keys_are_hashed_to_fit_191_chars(): void
    {
        $a = $this->payment(str_repeat('x', 300), 't1')->idempotencyKey();
        $b = $this->payment(str_repeat('x', 300), 't2')->idempotencyKey();

        $this->assertLessThanOrEqual(191, strlen($a));
        $this->assertStringStartsWith('bri:va:sha256:', $a);
        $this->assertNotSame($a, $b, 'tenant stays part of the key');
    }
}

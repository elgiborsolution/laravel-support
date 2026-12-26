<?php

namespace ElgiborSolution\Support\Payments;

use DateTimeImmutable;

/**
 * A settled, verified, first-time payment. Bank packages fire an event implementing this once,
 * after commit, so an app writes its journal in one listener for every provider:
 *
 *   Event::listen(PaymentReceived::class, WritePaymentJournal::class);
 *
 * Use idempotencyKey() as the journal's idempotency key so a replay never posts twice.
 */
interface PaymentReceived
{
    /** Provider slug: bni, bri, bca, ... */
    public function provider(): string;

    /** Lowercase channel: va or qris. */
    public function channel(): string;

    /** The provider payment request id; unique per provider + channel + tenant. */
    public function reference(): string;

    /** Amount paid as a bcmath decimal string with exactly two decimals, e.g. "150000.00". Never a float. */
    public function amount(): string;

    /** ISO 4217 currency, e.g. IDR. */
    public function currency(): string;

    /** When the provider reports the payment, else when it was settled. */
    public function paidAt(): DateTimeImmutable;

    /** Tenant key of a tenant-route payment, else null. */
    public function tenant(): ?string;

    /** @return array<string, mixed> provider payload as received (no tokens or secrets) */
    public function raw(): array;

    /** "{provider}:{channel}:{tenant|-}:{reference}", hashed when longer than 191 chars. */
    public function idempotencyKey(): string;
}

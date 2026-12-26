<?php

namespace ElgiborSolution\Support\Payments;

use DateTimeImmutable;

/**
 * A signature-verified, first-time, settled payment. Bank packages fire an event implementing this
 * once, after commit, so an app writes its journal in one listener for every provider:
 *
 *   Event::listen(PaymentReceived::class, WritePaymentJournal::class); // a queued listener
 *
 * Use idempotencyKey() as the journal's idempotency key so a replay never posts twice. Getters return
 * values captured when the payment settled (safe for queued listeners; no model re-fetch).
 */
interface PaymentReceived
{
    /** Provider slug: bni, bri, bca, ... */
    public function provider(): string;

    /** Lowercase channel: va or qris. */
    public function channel(): string;

    /** The provider payment request id; unique per provider + channel + tenant. */
    public function reference(): string;

    /** Amount paid as a bcmath decimal string with exactly two decimals, e.g. "150000.00" (see Amount::normalize()). Never a float. */
    public function amount(): string;

    /** ISO 4217 currency from the provider payload, else the provider's only currency (IDR). */
    public function currency(): string;

    /**
     * True when the amount was checked against a stored bill. False only where the package allows
     * unbilled payments (e.g. BRI require_stored_bill=false): the payment is real, the amount unchecked.
     */
    public function verified(): bool;

    /** When the provider reports the payment, else when it was settled. */
    public function paidAt(): DateTimeImmutable;

    /** Tenant key of a tenant-route payment, else null (never '' or a provider placeholder such as 'default'). */
    public function tenant(): ?string;

    /** @return array<string, mixed> provider payload as received (no tokens or secrets) */
    public function raw(): array;

    /** "{provider}:{channel}:{tenant}:{reference}" (tenant empty when null; tenant/reference rawurlencoded), sha256 form above 191 chars. */
    public function idempotencyKey(): string;
}

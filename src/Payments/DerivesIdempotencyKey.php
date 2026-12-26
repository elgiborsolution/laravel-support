<?php

namespace ElgiborSolution\Support\Payments;

/** idempotencyKey() for PaymentReceived implementations. */
trait DerivesIdempotencyKey
{
    public function idempotencyKey(): string
    {
        $key = implode(':', [$this->provider(), $this->channel(), $this->tenant() ?? '-', $this->reference()]);

        // 191 = max length of laravel-accounting's idempotency_key column.
        return strlen($key) <= 191 ? $key : $this->provider().':'.$this->channel().':sha256:'.hash('sha256', $key);
    }
}

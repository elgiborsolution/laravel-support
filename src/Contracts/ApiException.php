<?php

namespace ElgiborSolution\Support\Contracts;

/**
 * A domain exception whose message is safe to show. On package API routes it renders as
 * {status: status(), message, data: null, errors: null, code: errorCode()}.
 */
interface ApiException
{
    /** HTTP status, e.g. 409 or 422. */
    public function status(): int;

    /** Stable machine-readable code, e.g. ACCOUNTING_PERIOD_LOCKED. */
    public function errorCode(): string;
}

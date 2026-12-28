<?php

namespace ElgiborSolution\Support\Lifecycle;

use ElgiborSolution\Support\Contracts\ApiException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A refused lifecycle action. The message is safe to show. Codes: LIFECYCLE_FORBIDDEN (403),
 * LIFECYCLE_TRANSITION_NOT_ALLOWED (422), LIFECYCLE_REASON_REQUIRED (422).
 */
class LifecycleException extends HttpException implements ApiException
{
    public const FORBIDDEN = 'LIFECYCLE_FORBIDDEN';

    public const NOT_ALLOWED = 'LIFECYCLE_TRANSITION_NOT_ALLOWED';

    public const REASON_REQUIRED = 'LIFECYCLE_REASON_REQUIRED';

    public function __construct(int $status, private readonly string $apiCode, string $message)
    {
        parent::__construct($status, $message);
    }

    public static function forbidden(): self
    {
        return new self(403, self::FORBIDDEN, 'This action is unauthorized.');
    }

    public static function notAllowed(string $message): self
    {
        return new self(422, self::NOT_ALLOWED, $message);
    }

    public static function reasonRequired(): self
    {
        return new self(422, self::REASON_REQUIRED, 'A reason is required for this action.');
    }

    public function status(): int
    {
        return $this->getStatusCode();
    }

    public function errorCode(): string
    {
        return $this->apiCode;
    }
}

<?php

declare(strict_types=1);

namespace AEDFinder\Support;

use InvalidArgumentException;

/**
 * Input that parses but fails a business rule.
 *
 * Carries a stable machine code and an HTTP status so the router can map
 * it straight onto a JSON error the Android client can branch on, and so
 * the mobile app never has to parse English prose.
 */
final class ValidationException extends InvalidArgumentException
{
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status = 422,
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }
}

<?php

declare(strict_types=1);

namespace AEDFinder\Portal;

/**
 * A portal request that must not continue: redirect to login, or a 403.
 *
 * Thrown rather than rendered in place so the router owns the single
 * place where a denial becomes a response — and the single place that
 * writes the ACCESS_DENIED audit row.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly ?string $redirectTo = null,
    ) {
        parent::__construct($message);
    }

    public static function redirect(string $to): self
    {
        return new self(302, 'Redirecting', $to);
    }

    public static function forbidden(string $message = 'You do not have permission to view this page.'): self
    {
        return new self(403, $message);
    }

    public static function notFound(string $message = 'Page not found.'): self
    {
        return new self(404, $message);
    }
}

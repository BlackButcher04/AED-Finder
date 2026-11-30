<?php

declare(strict_types=1);

namespace AEDFinder\Http;

final class Response
{
    /** @param array<string, mixed> $payload */
    public static function json(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            // Do not advertise the exact PHP build: it is free
            // reconnaissance and appears in every response otherwise.
            header_remove('X-Powered-By');
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: same-origin');
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        exit;
    }

    /**
     * Error envelope is stable so the Android client can branch on `code`
     * and never has to match English text.
     */
    public static function error(string $code, string $message, int $status = 400): never
    {
        self::json([
            'error' => [
                'code'    => $code,
                'message' => $message,
            ],
        ], $status);
    }
}

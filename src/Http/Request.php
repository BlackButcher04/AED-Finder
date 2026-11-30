<?php

declare(strict_types=1);

namespace AEDFinder\Http;

use JsonException;

final class Request
{
    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    private function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query,
        private readonly array $body,
        private readonly array $headers,
        private readonly string $ip,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $rawPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path    = is_string($rawPath) && $rawPath !== '' ? rtrim($rawPath, '/') : '';
        $path    = $path === '' ? '/' : $path;

        $body        = [];
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        $isForm      = str_starts_with($contentType, 'application/x-www-form-urlencoded')
            || str_starts_with($contentType, 'multipart/form-data');

        // The API posts JSON; the portal posts HTML forms. Both arrive at
        // this one front controller, so both are parsed here rather than
        // each caller sniffing $_POST for itself.
        if ($isForm) {
            $body = $_POST;
        } else {
            $raw = file_get_contents('php://input');

            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);

                if (!is_array($decoded)) {
                    throw new JsonException('Request body must be a JSON object.');
                }

                $body = $decoded;
            }
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        return new self($method, $path, $_GET, $body, $headers, self::clientIp());
    }

    /**
     * mod_remoteip has already replaced REMOTE_ADDR with the value of
     * CF-Connecting-IP, so this is the real client and not cloudflared's
     * loopback address. Without that module every AUDIT_TRAIL.ip_address
     * row would read 127.0.0.1.
     */
    private static function clientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : '0.0.0.0';
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(string $key, ?string $default = null): ?string
    {
        $value = $this->query[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->body;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('authorization');

        if ($header === null) {
            return null;
        }

        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public function ip(): string
    {
        return $this->ip;
    }
}

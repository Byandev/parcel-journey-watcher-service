<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An artemis-api request failed. Only the endpoint and status are kept,
 * never the response body (the stores endpoint returns API keys).
 */
class ArtemisRequestFailed extends RuntimeException
{
    public static function withStatus(string $endpoint, int $status): self
    {
        return new self("artemis-api {$endpoint} failed with HTTP {$status}.");
    }

    /**
     * A rejected token request. Only the standard OAuth error fields are
     * kept (e.g. invalid_scope, invalid_client); they never hold secrets.
     */
    public static function tokenRejected(int $status, mixed $error, mixed $hint): self
    {
        $details = collect([$error, $hint])
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->map(fn (string $value): string => mb_substr($value, 0, 200))
            ->implode(': ');

        return new self("artemis-api POST /oauth/token failed with HTTP {$status}".($details === '' ? '.' : " ({$details})."));
    }

    public static function invalidResponse(string $endpoint): self
    {
        return new self("artemis-api {$endpoint} returned an unexpected response body.");
    }
}

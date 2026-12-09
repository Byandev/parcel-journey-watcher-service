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

    public static function invalidResponse(string $endpoint): self
    {
        return new self("artemis-api {$endpoint} returned an unexpected response body.");
    }
}

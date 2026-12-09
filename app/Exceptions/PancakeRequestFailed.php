<?php

namespace App\Exceptions;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * A Pancake request failed after retries. The message never contains the
 * API key, and the original exception (whose message holds the full URL)
 * is deliberately not chained.
 */
class PancakeRequestFailed extends RuntimeException
{
    public static function withStatus(int $pancakeShopId, int $status): self
    {
        return new self("Pancake request for shop {$pancakeShopId} failed with HTTP {$status}.");
    }

    public static function connection(int $pancakeShopId, string $reason, #[\SensitiveParameter] string $apiKey): self
    {
        $reason = Str::of($reason)
            ->replace($apiKey, '[redacted]')
            ->replaceMatches('/api_key=[^&\s"\']*/', 'api_key=[redacted]')
            ->limit(500)
            ->toString();

        return new self("Pancake request for shop {$pancakeShopId} failed: {$reason}");
    }

    public static function invalidResponse(int $pancakeShopId): self
    {
        return new self("Pancake returned an unexpected response body for shop {$pancakeShopId}.");
    }
}

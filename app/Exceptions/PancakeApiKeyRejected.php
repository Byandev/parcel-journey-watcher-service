<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Pancake answered 403: the store's API key is invalid.
 */
class PancakeApiKeyRejected extends RuntimeException
{
    public static function forShop(int $pancakeShopId): self
    {
        return new self("Pancake rejected the API key for shop {$pancakeShopId} (HTTP 403).");
    }
}

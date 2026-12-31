<?php

namespace App\Data;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;

/**
 * A Pancake store to watch, as returned by artemis-api.
 *
 * The API key must never reach the database, logs, exceptions or job
 * payloads: it is redacted from debug and JSON output, and the object
 * refuses to be serialized. Pass the store_id around instead.
 */
final class PancakeStore implements JsonSerializable
{
    private readonly string $apiKey;

    public function __construct(
        public readonly string $storeId,
        public readonly string $name,
        public readonly int $pancakeShopId,
        #[\SensitiveParameter] string $apiKey,
        public readonly ?string $pancakePageId = null,
    ) {
        $this->apiKey = $apiKey;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        $storeId = $data['store_id'] ?? null;
        $pancakeShopId = $data['pancake_shop_id'] ?? null;
        $apiKey = $data['api_key'] ?? null;
        $name = $data['name'] ?? '';
        $pancakePageId = $data['pancake_page_id'] ?? null;

        if (! is_string($storeId) || $storeId === '' || ! is_numeric($pancakeShopId) || ! is_string($apiKey) || $apiKey === '') {
            throw new InvalidArgumentException('artemis-api returned a store without store_id, pancake_shop_id or api_key.');
        }

        return new self(
            $storeId,
            is_string($name) ? $name : '',
            (int) $pancakeShopId,
            $apiKey,
            is_scalar($pancakePageId) && (string) $pancakePageId !== '' ? (string) $pancakePageId : null,
        );
    }

    public function apiKey(): string
    {
        return $this->apiKey;
    }

    /**
     * Plain array for the encrypted store cache only.
     *
     * @return array{store_id: string, name: string, pancake_shop_id: int, pancake_page_id: string|null, api_key: string}
     */
    public function toCacheArray(): array
    {
        return [
            ...$this->jsonSerialize(),
            'api_key' => $this->apiKey,
        ];
    }

    /**
     * @return array{store_id: string, name: string, pancake_shop_id: int, pancake_page_id: string|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'store_id' => $this->storeId,
            'name' => $this->name,
            'pancake_shop_id' => $this->pancakeShopId,
            'pancake_page_id' => $this->pancakePageId,
        ];
    }

    /**
     * @return array{store_id: string, name: string, pancake_shop_id: int, pancake_page_id: string|null, api_key: string}
     */
    public function __debugInfo(): array
    {
        return [...$this->jsonSerialize(), 'api_key' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('PancakeStore must not be serialized; pass the store_id instead.');
    }
}

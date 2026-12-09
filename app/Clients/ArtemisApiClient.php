<?php

namespace App\Clients;

use App\Data\PancakeStore;
use App\Exceptions\ArtemisRequestFailed;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Client for artemis-api's internal order-monitor endpoints (OAuth2 client
 * credentials). The access token and the store list are cached encrypted.
 */
class ArtemisApiClient
{
    public const string TOKEN_CACHE_KEY = 'watcher:artemis:token';

    public const string STORES_CACHE_KEY = 'watcher:stores';

    /**
     * Stores loaded by this process, keyed by store_id.
     *
     * @var array<string, PancakeStore>|null
     */
    private ?array $stores = null;

    /**
     * Fetch the stores to watch and refresh the encrypted store cache.
     *
     * @return array<string, PancakeStore>
     *
     * @throws ArtemisRequestFailed
     * @throws ConnectionException
     */
    public function fetchStores(): array
    {
        $path = config()->string('watcher.artemis.stores_path');
        $response = $this->send(fn (PendingRequest $request): Response => $request->get($path));

        if (! $response->successful()) {
            throw ArtemisRequestFailed::withStatus("GET {$path}", $response->status());
        }

        $rows = $response->json('data');

        if (! is_array($rows)) {
            throw ArtemisRequestFailed::invalidResponse("GET {$path}");
        }

        $stores = [];

        foreach ($rows as $row) {
            try {
                $store = PancakeStore::fromArray(is_array($row) ? $row : []);
            } catch (InvalidArgumentException $exception) {
                Log::warning('Skipping an invalid store returned by artemis-api.', [
                    'store_id' => is_array($row) && is_string($row['store_id'] ?? null) ? $row['store_id'] : null,
                ]);

                continue;
            }

            $stores[$store->storeId] = $store;
        }

        Cache::put(
            self::STORES_CACHE_KEY,
            Crypt::encryptString(json_encode(
                array_values(array_map(fn (PancakeStore $store): array => $store->toCacheArray(), $stores)),
                JSON_THROW_ON_ERROR,
            )),
            config()->integer('watcher.artemis.stores_cache_ttl_seconds'),
        );

        return $this->stores = $stores;
    }

    /**
     * Look a store up from memory, then the encrypted cache, then artemis-api.
     *
     * @throws ArtemisRequestFailed
     * @throws ConnectionException
     */
    public function store(string $storeId): ?PancakeStore
    {
        $this->stores ??= $this->cachedStores() ?? $this->fetchStores();

        return $this->stores[$storeId] ?? null;
    }

    /**
     * POST one batch of order updates. The caller decides what the status means.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws ArtemisRequestFailed when no access token can be obtained
     * @throws ConnectionException
     */
    public function pushOrderUpdates(array $body): Response
    {
        $path = config()->string('watcher.artemis.order_updates_path');

        return $this->send(fn (PendingRequest $request): Response => $request->post($path, $body));
    }

    /**
     * Send an authenticated request, refreshing the token once on a 401.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    private function send(Closure $call): Response
    {
        $response = $call($this->request()->withToken($this->accessToken()));

        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);

            $response = $call($this->request()->withToken($this->accessToken()));
        }

        return $response;
    }

    private function accessToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget(self::TOKEN_CACHE_KEY);
            }
        }

        $response = $this->request()->asForm()->post(config()->string('watcher.artemis.token_path'), [
            'grant_type' => 'client_credentials',
            'client_id' => config()->string('watcher.artemis.client_id'),
            'client_secret' => config()->string('watcher.artemis.client_secret'),
            'scope' => config()->string('watcher.artemis.scope'),
        ]);

        if (! $response->successful()) {
            throw ArtemisRequestFailed::tokenRejected($response->status(), $response->json('error'), $response->json('hint'));
        }

        $token = $response->json('access_token');
        $expiresIn = $response->json('expires_in');

        if (! is_string($token) || $token === '') {
            throw ArtemisRequestFailed::invalidResponse('POST '.config()->string('watcher.artemis.token_path'));
        }

        $ttl = (is_numeric($expiresIn) ? (int) $expiresIn : 0) - config()->integer('watcher.artemis.token_expiry_margin_seconds');

        if ($ttl > 0) {
            Cache::put(self::TOKEN_CACHE_KEY, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    /**
     * @return array<string, PancakeStore>|null
     */
    private function cachedStores(): ?array
    {
        $cached = Cache::get(self::STORES_CACHE_KEY);

        if (! is_string($cached)) {
            return null;
        }

        try {
            $rows = json_decode(Crypt::decryptString($cached), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($rows)) {
            return null;
        }

        $stores = [];

        foreach ($rows as $row) {
            $store = PancakeStore::fromArray(is_array($row) ? $row : []);
            $stores[$store->storeId] = $store;
        }

        return $stores;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(config()->string('watcher.artemis.url'))
            ->acceptJson()
            ->connectTimeout(config()->integer('watcher.artemis.connect_timeout'))
            ->timeout(config()->integer('watcher.artemis.timeout'));
    }
}

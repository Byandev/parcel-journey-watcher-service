<?php

namespace App\Clients;

use App\Data\PancakeStore;
use App\Exceptions\PancakeApiKeyRejected;
use App\Exceptions\PancakeRequestFailed;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Client for the Pancake POS orders endpoint. Requests are throttled per
 * shop and retried on 429, 5xx and connection errors. Errors never carry the
 * API key, which Pancake requires as a query parameter.
 */
class PancakeClient
{
    /**
     * Pancake's order source ID for orders that came through a Facebook page.
     */
    public const int FACEBOOK_ORDER_SOURCE = -1;

    /**
     * Fetch one page of a shop's orders: only the store's page's when it has one.
     *
     * @param  list<int>  $statuses  sent as repeated filter_status[]
     * @param  string  $updateStatus  a time field (inserted_at, updated_at) or a status code
     * @return array{orders: list<array<array-key, mixed>>, total_pages: int}
     *
     * @throws PancakeApiKeyRejected
     * @throws PancakeRequestFailed
     */
    public function orders(
        PancakeStore $store,
        array $statuses,
        string $updateStatus,
        CarbonInterface $from,
        CarbonInterface $to,
        int $page,
    ): array {
        $this->throttle($store->pancakeShopId);

        $query = http_build_query([
            'api_key' => $store->apiKey(),
            'updateStatus' => $updateStatus,
            'startDateTime' => $from->getTimestamp(),
            'endDateTime' => $to->getTimestamp(),
            'page_number' => $page,
            'page_size' => config()->integer('watcher.pancake.page_size'),
        ]);

        foreach ($statuses as $status) {
            $query .= '&'.rawurlencode('filter_status[]').'='.$status;
        }

        // Only the orders that came through the store's Facebook page, as artemis-api's own
        // Pancake sync fetches them: order source -1 (Facebook) and the page.
        if ($store->pancakePageId !== null) {
            $query .= '&'.rawurlencode('order_sources[]').'='.self::FACEBOOK_ORDER_SOURCE;
            $query .= '&'.rawurlencode('order_sources[]').'='.rawurlencode($store->pancakePageId);
        }

        try {
            $response = Http::baseUrl(config()->string('watcher.pancake.url'))
                ->acceptJson()
                ->connectTimeout(config()->integer('watcher.pancake.connect_timeout'))
                ->timeout(config()->integer('watcher.pancake.timeout'))
                ->retry($this->retryDelays(), 0, fn (Throwable $exception): bool => $this->isTransient($exception), throw: false)
                ->get("/shops/{$store->pancakeShopId}/orders?{$query}");
        } catch (ConnectionException $exception) {
            throw PancakeRequestFailed::connection($store->pancakeShopId, $exception->getMessage(), $store->apiKey());
        }

        if ($response->status() === 403) {
            throw PancakeApiKeyRejected::forShop($store->pancakeShopId);
        }

        if (! $response->successful()) {
            throw PancakeRequestFailed::withStatus($store->pancakeShopId, $response->status());
        }

        $orders = $response->json('data');
        $totalPages = $response->json('total_pages');

        if (! is_array($orders)) {
            throw PancakeRequestFailed::invalidResponse($store->pancakeShopId);
        }

        return [
            'orders' => array_values(array_filter(
                $orders,
                fn (mixed $order): bool => is_array($order) && isset($order['id']),
            )),
            'total_pages' => is_numeric($totalPages) ? (int) $totalPages : 0,
        ];
    }

    /**
     * Block until the shop is under its configured request rate.
     */
    private function throttle(int $pancakeShopId): void
    {
        $key = "pancake:shop:{$pancakeShopId}";
        $maxRequests = config()->integer('watcher.pancake.rate_limit.max_requests');

        while (RateLimiter::tooManyAttempts($key, $maxRequests)) {
            Sleep::for(max(1, RateLimiter::availableIn($key)))->seconds();
        }

        RateLimiter::hit($key, config()->integer('watcher.pancake.rate_limit.per_seconds'));
    }

    private function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof RequestException
            && ($exception->response->status() === 429 || $exception->response->serverError());
    }

    /**
     * @return list<int>
     */
    private function retryDelays(): array
    {
        $delays = config()->array('watcher.pancake.retry_delays_ms');

        return array_values(array_map(fn (mixed $delay): int => is_numeric($delay) ? (int) $delay : 0, $delays));
    }
}

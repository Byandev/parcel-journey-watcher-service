<?php

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)
    ->use(LazilyRefreshDatabase::class)
    ->beforeEach(function () {
        Http::preventStrayRequests();

        config([
            'watcher.artemis.url' => 'https://artemis.test',
            'watcher.artemis.client_id' => 'watcher-client',
            'watcher.artemis.client_secret' => 'watcher-client-secret',
            'watcher.pancake.url' => 'https://pancake.test/api/v1',
            'watcher.pancake.retry_delays_ms' => [0, 0],
            'watcher.watch_from' => '2026-12-01',
            'watcher.dry_run' => false,
            'watcher.horizon.username' => null,
            'watcher.horizon.password' => null,
            'watcher.horizon.allowed_ips' => [],
        ]);
    })
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Fixtures
|--------------------------------------------------------------------------
*/

const STORE_ID = '0b9f6c1e-6a52-4c3e-9d0a-5f1d2e3a4b5c';
const OTHER_STORE_ID = '7c2d8e4f-1a2b-4c5d-8e9f-0a1b2c3d4e5f';
const SHOP_ID = 123456;
const OTHER_SHOP_ID = 654321;
const API_KEY = 'pk_live_this-key-must-never-leak';
const OTHER_API_KEY = 'pk_live_other-key-must-never-leak';

/**
 * @return array{store_id: string, name: string, pancake_shop_id: int, pancake_page_id: string|null, api_key: string}
 */
function artemisStore(string $storeId = STORE_ID, int $shopId = SHOP_ID, string $apiKey = API_KEY, ?string $pageId = null): array
{
    return ['store_id' => $storeId, 'name' => 'Glow Beauty PH', 'pancake_shop_id' => $shopId, 'pancake_page_id' => $pageId, 'api_key' => $apiKey];
}

/**
 * Fake the artemis-api token and store-list endpoints.
 *
 * @param  list<array<string, mixed>>|null  $stores
 */
function fakeArtemisStores(?array $stores = null): void
{
    Http::fake([
        'artemis.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'artemis-token']),
        'artemis.test/api/v1/erp/order-monitor/stores' => Http::response(['data' => $stores ?? [artemisStore()]]),
    ]);
}

/**
 * A Pancake order as returned by GET /shops/{id}/orders.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pancakeOrder(array $overrides = []): array
{
    return array_replace([
        'id' => 1001,
        'status' => 2,
        'inserted_at' => '2026-12-02T03:00:00',
        'note' => 'Leave at the guard house',
        'partner' => [
            'extend_code' => 'JT0000000001',
            'partner_name' => 'J&T Express',
            'partner_id' => 15,
            'updated_at' => '2026-12-03T08:00:00',
        ],
        'status_history' => [
            ['status' => 0, 'updated_at' => '2026-12-02T03:00:00'],
            ['status' => 1, 'updated_at' => '2026-12-02T04:00:00'],
            ['status' => 9, 'updated_at' => '2026-12-02T09:00:00'],
            ['status' => 2, 'updated_at' => '2026-12-03T08:00:00'],
        ],
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $orders
 */
function pancakePage(array $orders, int $totalPages = 1): PromiseInterface
{
    return Http::response(['success' => true, 'data' => $orders, 'total_pages' => $totalPages]);
}

/**
 * The query parameters of a faked request, with filter_status[] as a list.
 *
 * @return array<string, mixed>
 */
function queryOf(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

function isPancakeOrdersRequest(Request $request, int $shopId = SHOP_ID): bool
{
    return str_starts_with($request->url(), 'https://pancake.test/api/v1/shops/'.$shopId.'/orders');
}

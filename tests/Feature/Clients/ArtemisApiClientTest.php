<?php

use App\Clients\ArtemisApiClient;
use App\Exceptions\ArtemisRequestFailed;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function tokenRequests(): int
{
    return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/oauth/token'))->count();
}

it('requests a client-credentials token and reuses it until it expires', function () {
    Http::fake([
        'artemis.test/oauth/token' => Http::response(['expires_in' => 3600, 'access_token' => 'token-1']),
        'artemis.test/api/v1/erp/order-monitor/order-updates' => Http::response(),
    ]);
    $client = app(ArtemisApiClient::class);

    $client->pushOrderUpdates(['batch_id' => 'a']);
    app(ArtemisApiClient::class)->pushOrderUpdates(['batch_id' => 'b']);

    expect(tokenRequests())->toBe(1);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth/token')
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'watcher-client'
        && $request['client_secret'] === 'watcher-client-secret'
        && $request['scope'] === 'order-monitor');
});

it('requests a new token once the cached one is about to expire', function () {
    $this->travelTo('2026-12-09 10:00:00');
    Http::fake([
        'artemis.test/oauth/token' => Http::response(['expires_in' => 600, 'access_token' => 'token-1']),
        'artemis.test/api/v1/erp/order-monitor/order-updates' => Http::response(),
    ]);
    app(ArtemisApiClient::class)->pushOrderUpdates(['batch_id' => 'a']);
    $this->travelTo('2026-12-09 10:09:01');

    app(ArtemisApiClient::class)->pushOrderUpdates(['batch_id' => 'b']);

    expect(tokenRequests())->toBe(2);
});

it('refreshes the token and retries once on a 401', function () {
    Http::fake([
        'artemis.test/oauth/token' => Http::sequence()
            ->push(['expires_in' => 3600, 'access_token' => 'expired-token'])
            ->push(['expires_in' => 3600, 'access_token' => 'fresh-token']),
        'artemis.test/api/v1/erp/order-monitor/order-updates' => Http::sequence()
            ->push(['message' => 'Unauthenticated.'], 401)
            ->push(['synced' => true], 200),
    ]);

    $response = app(ArtemisApiClient::class)->pushOrderUpdates(['batch_id' => 'a']);

    expect($response->status())->toBe(200);
    expect(tokenRequests())->toBe(2);
    Http::assertSentInOrder([
        fn (Request $request) => str_ends_with($request->url(), '/oauth/token'),
        fn (Request $request) => $request->hasHeader('Authorization', 'Bearer expired-token'),
        fn (Request $request) => str_ends_with($request->url(), '/oauth/token'),
        fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fresh-token'),
    ]);
});

it('returns the second 401 instead of refreshing again', function () {
    Http::fake([
        'artemis.test/oauth/token' => Http::response(['expires_in' => 3600, 'access_token' => 'token']),
        'artemis.test/api/v1/erp/order-monitor/order-updates' => Http::response(['message' => 'Unauthenticated.'], 401),
    ]);

    $response = app(ArtemisApiClient::class)->pushOrderUpdates(['batch_id' => 'a']);

    expect($response->status())->toBe(401);
    expect(tokenRequests())->toBe(2);
    Http::assertSentCount(4);
});

it('looks stores up from the encrypted cache without calling artemis-api again', function () {
    fakeArtemisStores();
    app(ArtemisApiClient::class)->fetchStores();

    $store = app(ArtemisApiClient::class)->store(STORE_ID);

    expect($store)->pancakeShopId->toBe(SHOP_ID);
    expect($store->apiKey())->toBe(API_KEY);
    Http::assertSentCount(2);
});

it('fetches the stores again once the cache expires after 10 minutes', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    app(ArtemisApiClient::class)->fetchStores();
    $this->travelTo('2026-12-09 10:10:01');

    app(ArtemisApiClient::class)->store(STORE_ID);

    Http::assertSentCount(3);
});

it('explains why artemis-api rejected the token request', function () {
    Http::fake([
        'artemis.test/oauth/token' => Http::response([
            'error' => 'invalid_scope',
            'error_description' => 'The requested scope is invalid, unknown, or malformed',
            'hint' => 'Check the `order-monitor` scope',
        ], 400),
    ]);

    expect(fn () => app(ArtemisApiClient::class)->fetchStores())
        ->toThrow(ArtemisRequestFailed::class, 'artemis-api POST /oauth/token failed with HTTP 400 (invalid_scope: Check the `order-monitor` scope).');
});

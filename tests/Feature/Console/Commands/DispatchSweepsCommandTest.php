<?php

use App\Enums\SweepKind;
use App\Enums\SweepStatus;
use App\Jobs\SweepStoreJob;
use App\Models\Order;
use App\Models\Sweep;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

it('queues one sweep job per store on the sweeps queue', function (string $kind, SweepKind $expected) {
    fakeArtemisStores([artemisStore(), artemisStore(OTHER_STORE_ID, OTHER_SHOP_ID, OTHER_API_KEY)]);
    Queue::fake([SweepStoreJob::class]);

    $this->artisan('watcher:sweep', ['kind' => $kind])->assertSuccessful();

    expect(Queue::pushed(SweepStoreJob::class)->map(fn (SweepStoreJob $job) => [$job->storeId, $job->kind, $job->queue])->all())
        ->toBe([[STORE_ID, $expected, 'sweeps'], [OTHER_STORE_ID, $expected, 'sweeps']]);
})->with([
    'shipped' => ['shipped', SweepKind::Shipped],
    'updated' => ['updated', SweepKind::Updated],
    'finished' => ['finished', SweepKind::Finished],
]);

it('only queues the stores given with --store', function () {
    fakeArtemisStores([artemisStore(), artemisStore(OTHER_STORE_ID, OTHER_SHOP_ID, OTHER_API_KEY)]);
    Queue::fake([SweepStoreJob::class]);

    $this->artisan('watcher:sweep', ['kind' => 'shipped', '--store' => [OTHER_STORE_ID]])->assertSuccessful();

    Queue::assertPushed(SweepStoreJob::class, 1);
    Queue::assertPushed(SweepStoreJob::class, fn (SweepStoreJob $job) => $job->storeId === OTHER_STORE_ID);
});

it('rejects an unknown sweep kind', function () {
    Queue::fake([SweepStoreJob::class]);

    $this->artisan('watcher:sweep', ['kind' => 'everything'])->assertFailed();

    Queue::assertNothingPushed();
});

it('refuses to start a shipped sweep without WATCHER_WATCH_FROM', function () {
    config(['watcher.watch_from' => null]);
    Queue::fake([SweepStoreJob::class]);

    $this->artisan('watcher:sweep', ['kind' => 'shipped'])->assertFailed();

    Queue::assertNothingPushed();
});

it('skips a store whose API key Pancake rejects and still sweeps the others', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores([artemisStore(), artemisStore(OTHER_STORE_ID, OTHER_SHOP_ID, OTHER_API_KEY)]);
    Http::fake([
        'pancake.test/api/v1/shops/'.SHOP_ID.'/*' => Http::response(['success' => false, 'message' => 'Forbidden'], 403),
        'pancake.test/api/v1/shops/'.OTHER_SHOP_ID.'/*' => pancakePage([pancakeOrder()]),
    ]);
    Log::spy();

    $this->artisan('watcher:sweep', ['kind' => 'shipped'])->assertSuccessful();

    expect(Sweep::query()->where('store_id', STORE_ID)->sole())
        ->status->toBe(SweepStatus::Failed)
        ->error->toContain('403');
    expect(Sweep::query()->where('store_id', OTHER_STORE_ID)->sole()->status)->toBe(SweepStatus::Done);
    expect(Order::query()->pluck('store_id')->all())->toBe([OTHER_STORE_ID]);
    expect(Http::recorded(fn (Request $request) => isPancakeOrdersRequest($request))->count())->toBe(1);
    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context === ['store_id' => STORE_ID, 'kind' => 'shipped', 'pancake_shop_id' => SHOP_ID]);
});

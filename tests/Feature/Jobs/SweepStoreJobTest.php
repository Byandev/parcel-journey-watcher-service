<?php

use App\Enums\PushBatchStatus;
use App\Enums\SweepKind;
use App\Enums\SweepStatus;
use App\Exceptions\PancakeRequestFailed;
use App\Jobs\SweepStoreJob;
use App\Models\Order;
use App\Models\PushBatch;
use App\Models\Sweep;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function runSweep(SweepKind $kind = SweepKind::Shipped): void
{
    SweepStoreJob::dispatchSync(STORE_ID, $kind, CarbonImmutable::now());
}

it('creates an order row and a pending batch for a new order', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([pancakeOrder()])]);

    runSweep();

    $order = Order::query()->sole();
    $batch = PushBatch::query()->sole();
    expect($order)
        ->store_id->toBe(STORE_ID)
        ->pancake_order_id->toBe('1001')
        ->status->toBe(2)
        ->push_batch_id->toBe($batch->id)
        ->changed_at->toDateTimeString()->toBe('2026-12-09 10:00:00')
        ->finished_at->toBeNull();
    expect($batch)
        ->status->toBe(PushBatchStatus::Pending)
        ->order_count->toBe(1)
        ->sealed_at->not->toBeNull();
    expect($batch->payload)->toBe([[
        'pancake_order_id' => '1001',
        'status' => 2,
        'observed_at' => '2026-12-09T10:00:00+00:00',
        'fingerprint' => $order->fingerprint,
        'order' => pancakeOrder(),
    ]]);
    expect(Sweep::query()->sole())
        ->status->toBe(SweepStatus::Done)
        ->last_page->toBe(1)
        ->orders_seen->toBe(1)
        ->orders_changed->toBe(1);
});

it('leaves the order histories out of the batch payload', function () {
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([pancakeOrder([
        'histories' => [['editor_id' => 'abc', 'old' => ['note' => ''], 'new' => ['note' => 'Leave at the guard house']]],
    ])])]);

    runSweep();

    expect(PushBatch::query()->sole()->payload[0]['order'])
        ->not->toHaveKey('histories')
        ->toBe(pancakeOrder());
});

it('asks pancake only for the orders that came through the store\'s page', function () {
    fakeArtemisStores([artemisStore(pageId: '111222')]);
    Http::fake(['pancake.test/*' => pancakePage([])]);

    runSweep();

    Http::assertSent(fn (Request $request) => isPancakeOrdersRequest($request)
        && queryOf($request)['order_sources'] === ['-1', '111222']);
});

it('asks pancake for the whole shop\'s orders when the store has no page', function () {
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([])]);

    runSweep();

    Http::assertSent(fn (Request $request) => isPancakeOrdersRequest($request));
    Http::assertNotSent(fn (Request $request) => isPancakeOrdersRequest($request) && isset(queryOf($request)['order_sources']));
});

it('only updates last_seen_at for an unchanged order', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([pancakeOrder()])]);
    runSweep();
    $this->travelTo('2026-12-09 12:00:00');

    runSweep();

    expect(PushBatch::query()->count())->toBe(1);
    expect(Order::query()->sole())
        ->last_seen_at->toDateTimeString()->toBe('2026-12-09 12:00:00')
        ->changed_at->toDateTimeString()->toBe('2026-12-09 10:00:00');
});

it('queues a new batch when a watched field changes', function (array $change) {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    Http::fake([
        'pancake.test/*' => Http::sequence()
            ->push(['data' => [pancakeOrder()], 'total_pages' => 1])
            ->push(['data' => [array_replace_recursive(pancakeOrder(), $change)], 'total_pages' => 1]),
    ]);
    runSweep();
    $this->travelTo('2026-12-09 12:00:00');

    runSweep();

    $latest = PushBatch::query()->latest('id')->first();
    expect(PushBatch::query()->count())->toBe(2);
    expect(Order::query()->sole())
        ->push_batch_id->toBe($latest->id)
        ->changed_at->toDateTimeString()->toBe('2026-12-09 12:00:00');
    expect($latest->payload[0])->toMatchArray(array_intersect_key($change, ['status' => true]));
})->with([
    'tracking number' => [['partner' => ['extend_code' => 'JT0000000999']]],
    'status' => [['status' => 4, 'status_history' => [4 => ['status' => 4, 'updated_at' => '2026-12-09T11:00:00']]]],
]);

it('puts at most 100 orders in a batch', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $orders = array_map(fn (int $id): array => pancakeOrder(['id' => $id]), range(1, 250));
    Http::fake(['pancake.test/*' => function (Request $request) use ($orders) {
        $page = (int) queryOf($request)['page_number'];

        return pancakePage(array_slice($orders, ($page - 1) * 100, 100), 3);
    }]);

    runSweep();

    expect(PushBatch::query()->orderBy('id')->pluck('order_count')->all())->toBe([100, 100, 50]);
    expect(PushBatch::query()->whereNull('sealed_at')->count())->toBe(0);
    expect(Order::query()->count())->toBe(250);
});

it('puts at most the configured batch size in a batch', function () {
    config(['watcher.push.batch_size' => 50]);
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $orders = array_map(fn (int $id): array => pancakeOrder(['id' => $id]), range(1, 120));
    Http::fake(['pancake.test/*' => function (Request $request) use ($orders) {
        $page = (int) queryOf($request)['page_number'];

        return pancakePage(array_slice($orders, ($page - 1) * 100, 100), 2);
    }]);

    runSweep();

    expect(PushBatch::query()->orderBy('id')->pluck('order_count')->all())->toBe([50, 50, 20]);
    expect(PushBatch::query()->whereNull('sealed_at')->count())->toBe(0);
});

it('fetches open orders by inserted_at in monthly windows from WATCHER_WATCH_FROM', function () {
    $this->travelTo('2026-12-09 10:00:00');
    config(['watcher.watch_from' => '2026-10-15']);
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([])]);

    runSweep();

    $windows = Http::recorded(fn (Request $request) => isPancakeOrdersRequest($request))
        ->map(fn (array $pair) => queryOf($pair[0]))
        ->map(fn (array $query) => [
            CarbonImmutable::createFromTimestampUTC((int) $query['startDateTime'])->toDateTimeString(),
            CarbonImmutable::createFromTimestampUTC((int) $query['endDateTime'])->toDateTimeString(),
            $query['filter_status'],
            $query['updateStatus'],
            $query['api_key'],
        ])
        ->values()
        ->all();
    expect($windows)->toBe([
        ['2026-10-15 00:00:00', '2026-10-31 23:59:59', ['9', '2', '4'], 'inserted_at', API_KEY],
        ['2026-11-01 00:00:00', '2026-11-30 23:59:59', ['9', '2', '4'], 'inserted_at', API_KEY],
        ['2026-12-01 00:00:00', '2026-12-09 10:00:00', ['9', '2', '4'], 'inserted_at', API_KEY],
    ]);
    expect(Sweep::query()->where('status', SweepStatus::Done)->count())->toBe(3);
});

it('resumes a failed window from the last saved page', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $failPageTwo = true;
    Http::fake(['pancake.test/*' => function (Request $request) use (&$failPageTwo) {
        $page = (int) queryOf($request)['page_number'];

        if ($page === 2 && $failPageTwo) {
            return Http::response('Bad gateway', 502);
        }

        return pancakePage([pancakeOrder(['id' => $page])], 2);
    }]);
    expect(fn () => runSweep())->toThrow(PancakeRequestFailed::class);
    expect(Sweep::query()->sole())->status->toBe(SweepStatus::Failed)->last_page->toBe(1);
    $failPageTwo = false;
    $this->travelTo('2026-12-09 10:05:00');

    runSweep();

    $pagesAfterRetry = Http::recorded(fn (Request $request) => isPancakeOrdersRequest($request))
        ->map(fn (array $pair) => (int) queryOf($pair[0])['page_number'])
        ->all();
    expect(array_slice($pagesAfterRetry, -1))->toBe([2]);
    expect(Sweep::query()->sole())
        ->status->toBe(SweepStatus::Done)
        ->last_page->toBe(2)
        ->orders_seen->toBe(2);
    expect(Order::query()->count())->toBe(2);
});

it('fetches each finished status by the time the order reached it', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([])]);

    runSweep(SweepKind::Finished);

    $requests = Http::recorded(fn (Request $request) => isPancakeOrdersRequest($request))
        ->map(fn (array $pair) => queryOf($pair[0]))
        ->map(fn (array $query) => [$query['filter_status'], $query['updateStatus'], (int) $query['startDateTime']])
        ->values()
        ->all();
    $threeDaysAgo = CarbonImmutable::parse('2026-12-06 10:00:00')->getTimestamp();
    expect($requests)->toBe([
        [['3'], '3', $threeDaysAgo],
        [['5'], '5', $threeDaysAgo],
        [['6'], '6', $threeDaysAgo],
        [['15'], '15', $threeDaysAgo],
        [['16'], '16', $threeDaysAgo],
    ]);
});

it('sets finished_at when a tracked order reaches a finished status', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $received = pancakeOrder([
        'status' => 3,
        'status_history' => [...pancakeOrder()['status_history'], ['status' => 3, 'updated_at' => '2026-12-08T05:00:00']],
    ]);
    Http::fake(['pancake.test/*' => function (Request $request) use ($received) {
        return pancakePage(queryOf($request)['updateStatus'] === '3' ? [$received] : []);
    }]);

    runSweep(SweepKind::Finished);

    expect(Order::query()->sole())
        ->status->toBe(3)
        ->finished_at->toDateTimeString()->toBe('2026-12-09 10:00:00');
    expect(PushBatch::query()->sole()->payload[0]['status'])->toBe(3);
});

it('clears finished_at when an order goes back to an open status', function () {
    $this->travelTo('2026-12-09 10:00:00');
    Order::factory()->finished(now()->subDay())->create([
        'store_id' => STORE_ID,
        'pancake_order_id' => '1001',
    ]);
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([pancakeOrder(['status' => 4])])]);

    runSweep();

    expect(Order::query()->sole())->status->toBe(4)->finished_at->toBeNull();
});

it('ignores finished orders that never reached an open status', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $canceledBeforeShipping = pancakeOrder([
        'status' => 6,
        'partner' => null,
        'status_history' => [
            ['status' => 0, 'updated_at' => '2026-12-08T03:00:00'],
            ['status' => 6, 'updated_at' => '2026-12-08T04:00:00'],
        ],
    ]);
    Http::fake(['pancake.test/*' => function (Request $request) use ($canceledBeforeShipping) {
        return pancakePage(queryOf($request)['updateStatus'] === '6' ? [$canceledBeforeShipping] : []);
    }]);

    runSweep(SweepKind::Finished);

    expect(Order::query()->count())->toBe(0);
    expect(PushBatch::query()->count())->toBe(0);
});

it('refetches open and finished orders by updated_at over the configured lookback', function (int $lookbackDays, string $expectedFrom) {
    $this->travelTo('2026-12-09 10:00:00');
    config(['watcher.updated_lookback_days' => $lookbackDays]);
    fakeArtemisStores();
    Http::fake(['pancake.test/*' => pancakePage([])]);

    runSweep(SweepKind::Updated);

    $requests = Http::recorded(fn (Request $request) => isPancakeOrdersRequest($request))
        ->map(fn (array $pair) => queryOf($pair[0]))
        ->map(fn (array $query) => [
            $query['filter_status'],
            $query['updateStatus'],
            CarbonImmutable::createFromTimestampUTC((int) $query['startDateTime'])->toDateTimeString(),
            CarbonImmutable::createFromTimestampUTC((int) $query['endDateTime'])->toDateTimeString(),
        ])
        ->values()
        ->all();
    expect($requests)->toBe([
        [['9', '2', '4', '3', '5', '6', '15', '16'], 'updated_at', $expectedFrom, '2026-12-09 10:00:00'],
    ]);
})->with([
    'default 3 days' => [3, '2026-12-06 10:00:00'],
    'custom 7 days' => [7, '2026-12-02 10:00:00'],
]);

it('records shipped and finished orders from the updated sweep but ignores orders that never shipped', function () {
    $this->travelTo('2026-12-09 10:00:00');
    fakeArtemisStores();
    $returning = pancakeOrder(['id' => 1, 'status' => 4]);
    $received = pancakeOrder([
        'id' => 2,
        'status' => 3,
        'status_history' => [...pancakeOrder()['status_history'], ['status' => 3, 'updated_at' => '2026-12-08T05:00:00']],
    ]);
    $canceledBeforeShipping = pancakeOrder([
        'id' => 3,
        'status' => 6,
        'partner' => null,
        'status_history' => [['status' => 0, 'updated_at' => '2026-12-08T03:00:00'], ['status' => 6, 'updated_at' => '2026-12-08T04:00:00']],
    ]);
    Http::fake(['pancake.test/*' => pancakePage([$returning, $received, $canceledBeforeShipping])]);

    runSweep(SweepKind::Updated);

    expect(Order::query()->orderBy('pancake_order_id')->get(['pancake_order_id', 'status', 'finished_at'])->toArray())->toBe([
        ['pancake_order_id' => '1', 'status' => 4, 'finished_at' => null],
        ['pancake_order_id' => '2', 'status' => 3, 'finished_at' => '2026-12-09T10:00:00.000000Z'],
    ]);
    expect(PushBatch::query()->sole()->order_count)->toBe(2);
});

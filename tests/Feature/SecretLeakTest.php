<?php

use App\Clients\ArtemisApiClient;
use App\Data\PancakeStore;
use App\Exceptions\PancakeRequestFailed;
use App\Jobs\PushBatchJob;
use App\Jobs\SweepStoreJob;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Everything the watcher persisted, as one string.
 */
function databaseDump(): string
{
    return collect(['orders', 'push_batches', 'sweeps', 'failed_jobs'])
        ->map(fn (string $table) => json_encode(DB::table($table)->get()))
        ->implode("\n");
}

it('never writes a Pancake API key to the database, logs, cache or job payloads', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    fakeArtemisStores([artemisStore(), artemisStore(OTHER_STORE_ID, OTHER_SHOP_ID, OTHER_API_KEY)]);
    Http::fake([
        'pancake.test/api/v1/shops/'.SHOP_ID.'/*' => pancakePage([pancakeOrder()]),
        'pancake.test/api/v1/shops/'.OTHER_SHOP_ID.'/*' => fn ($request) => Http::failedConnection(
            'cURL error 28: Operation timed out after 30001 milliseconds for '.$request->url(),
        )($request),
    ]);
    Queue::fake([SweepStoreJob::class, PushBatchJob::class]);

    $this->artisan('watcher:sweep', ['kind' => 'shipped'])->assertSuccessful();
    $sweepJobs = Queue::pushed(SweepStoreJob::class);
    $failure = null;
    foreach ($sweepJobs as $job) {
        try {
            app()->call([unserialize(serialize($job)), 'handle']);
        } catch (PancakeRequestFailed $exception) {
            $failure = $exception;
        }
    }
    $this->artisan('watcher:push')->assertSuccessful();

    $serializedJobs = $sweepJobs->merge(Queue::pushed(PushBatchJob::class))->map(fn ($job) => serialize($job))->implode("\n");
    $leakSurfaces = [
        'database' => databaseDump(),
        'logs' => implode("\n", $logged),
        'serialized jobs' => $serializedJobs,
        'cached stores' => (string) Cache::get(ArtemisApiClient::STORES_CACHE_KEY),
        'exception' => $failure?->getMessage().' '.$failure?->getTraceAsString(),
    ];
    expect($failure)->toBeInstanceOf(PancakeRequestFailed::class);
    expect($failure->getPrevious())->toBeNull();
    expect($failure->getMessage())->toContain('api_key=[redacted]');
    foreach ($leakSurfaces as $surface => $contents) {
        expect($contents)
            ->not->toContain(API_KEY, "API key leaked into the {$surface}")
            ->not->toContain(OTHER_API_KEY, "API key leaked into the {$surface}");
    }
});

it('refuses to serialize a store and redacts its key from debug and JSON output', function () {
    $store = PancakeStore::fromArray(artemisStore());

    expect(fn () => serialize($store))->toThrow(LogicException::class);
    expect(print_r($store, true))->not->toContain(API_KEY);
    expect(json_encode($store))->not->toContain(API_KEY);
});

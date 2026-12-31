<?php

use App\Enums\PushBatchStatus;
use App\Jobs\PushBatchJob;
use App\Models\PushBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function fakeOrderUpdates(mixed $response): void
{
    Http::fake([
        'artemis.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 3600, 'access_token' => 'artemis-token']),
        'artemis.test/api/v1/erp/order-monitor/order-updates' => $response,
    ]);
}

it('marks the batch synced when artemis-api answers 200', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $batch = PushBatch::factory()->create(['store_id' => STORE_ID]);
    fakeOrderUpdates(Http::response(['synced' => true]));

    PushBatchJob::dispatchSync($batch->id);

    expect($batch->fresh())
        ->status->toBe(PushBatchStatus::Synced)
        ->synced_at->toDateTimeString()->toBe('2026-12-09 10:00:00')
        ->attempts->toBe(0);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://artemis.test/api/v1/erp/order-monitor/order-updates'
        && $request->hasHeader('Authorization', 'Bearer artemis-token')
        && $request['batch_id'] === $batch->uuid
        && $request['store_id'] === STORE_ID
        && json_decode($request->body(), true)['orders'] === $batch->payload);
});

it('sends each order exactly as pancake returned it, in its envelope', function () {
    $order = pancakeOrder();
    $batch = PushBatch::factory()->create(['payload' => [[
        'pancake_order_id' => '1001',
        'status' => 2,
        'observed_at' => '2026-12-09T10:00:00+00:00',
        'fingerprint' => 'abc',
        'order' => $order,
    ]]]);
    fakeOrderUpdates(Http::response());

    PushBatchJob::dispatchSync($batch->id);

    Http::assertSent(fn (Request $request) => (json_decode($request->body(), true)['orders'] ?? null) === [[
        'pancake_order_id' => '1001',
        'status' => 2,
        'observed_at' => '2026-12-09T10:00:00+00:00',
        'fingerprint' => 'abc',
        'order' => $order,
    ]]);
});

it('keeps the batch pending and backs off when the push fails', function (mixed $response, ?int $httpStatus) {
    $this->travelTo('2026-12-09 10:00:00');
    $batch = PushBatch::factory()->create();
    fakeOrderUpdates($response);

    PushBatchJob::dispatchSync($batch->id);

    expect($batch->fresh())
        ->status->toBe(PushBatchStatus::Pending)
        ->attempts->toBe(1)
        ->http_status->toBe($httpStatus)
        ->error->not->toBeEmpty()
        ->next_attempt_at->toDateTimeString()->toBe('2026-12-09 10:00:30');
})->with([
    'HTTP 500' => [fn () => Http::response('Server error', 500), 500],
    'HTTP 422' => [fn () => Http::response(['message' => 'Invalid'], 422), 422],
    'timeout' => [fn () => Http::failedConnection('cURL error 28: Operation timed out'), null],
]);

it('caps the backoff at one hour', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $batch = PushBatch::factory()->create(['attempts' => 8]);
    fakeOrderUpdates(Http::response('Server error', 500));

    PushBatchJob::dispatchSync($batch->id);

    expect($batch->fresh())
        ->attempts->toBe(9)
        ->next_attempt_at->toDateTimeString()->toBe('2026-12-09 11:00:00');
});

it('logs a warning when a batch reaches 10 attempts', function () {
    $batch = PushBatch::factory()->create(['attempts' => 9]);
    fakeOrderUpdates(Http::response('Server error', 500));
    Log::spy();

    PushBatchJob::dispatchSync($batch->id);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['batch_id'] === $batch->uuid && $context['attempts'] === 10);
});

it('does not warn before a batch reaches 10 attempts', function () {
    $batch = PushBatch::factory()->create(['attempts' => 8]);
    fakeOrderUpdates(Http::response('Server error', 500));
    Log::spy();

    PushBatchJob::dispatchSync($batch->id);

    Log::shouldNotHaveReceived('warning');
});

it('only logs the batch in dry-run mode', function () {
    $this->travelTo('2026-12-09 10:00:00');
    config(['watcher.dry_run' => true]);
    $batch = PushBatch::factory()->create();
    Http::fake();
    Log::spy();

    PushBatchJob::dispatchSync($batch->id);

    Http::assertNothingSent();
    expect($batch->fresh())
        ->status->toBe(PushBatchStatus::Pending)
        ->attempts->toBe(0)
        ->next_attempt_at->toDateTimeString()->toBe('2026-12-09 10:05:00');
    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['order_count'] === 1
            && $context['pancake_order_ids'] === [$batch->payload[0]['pancake_order_id']]);
});

it('does not send a batch that is already synced or still being filled', function (Closure $state) {
    $batch = PushBatch::factory()->state($state)->create();
    Http::fake();

    PushBatchJob::dispatchSync($batch->id);

    Http::assertNothingSent();
})->with([
    'synced' => [fn () => ['status' => PushBatchStatus::Synced, 'synced_at' => now()]],
    'unsealed' => [fn () => ['sealed_at' => null]],
]);

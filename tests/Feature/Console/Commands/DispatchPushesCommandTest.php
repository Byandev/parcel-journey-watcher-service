<?php

use App\Jobs\PushBatchJob;
use App\Models\PushBatch;
use Illuminate\Support\Facades\Queue;

it('queues due sealed batches oldest first and leases them until after the next run', function () {
    config(['watcher.push.every_minutes' => 5, 'watcher.push.lease_seconds' => 300]);
    $this->travelTo('2026-12-09 10:00:00');
    $oldest = PushBatch::factory()->create();
    $retryDue = PushBatch::factory()->create(['attempts' => 2, 'next_attempt_at' => now()->subMinute()]);
    PushBatch::factory()->create(['next_attempt_at' => now()->addMinute()]);
    PushBatch::factory()->unsealed()->create();
    PushBatch::factory()->synced()->create();
    Queue::fake([PushBatchJob::class]);

    $this->artisan('watcher:push')->assertSuccessful();

    expect(Queue::pushed(PushBatchJob::class)->map(fn (PushBatchJob $job) => $job->pushBatchId)->all())
        ->toBe([$oldest->id, $retryDue->id]);
    expect($oldest->fresh()->next_attempt_at->toDateTimeString())->toBe('2026-12-09 10:10:00');
    expect($retryDue->fresh()->next_attempt_at->toDateTimeString())->toBe('2026-12-09 10:10:00');
});

it('queues at most the per-minute limit for each minute until the next run', function () {
    config(['watcher.push.per_minute' => 2, 'watcher.push.every_minutes' => 5]);
    PushBatch::factory()->count(11)->create();
    Queue::fake([PushBatchJob::class]);

    $this->artisan('watcher:push')->assertSuccessful();

    Queue::assertPushed(PushBatchJob::class, 10);
});

it('spreads the queued batches over the minutes until the next run', function () {
    config(['watcher.push.every_minutes' => 5]);
    $this->travelTo('2026-12-09 10:00:00');
    PushBatch::factory()->count(2)->create();
    Queue::fake([PushBatchJob::class]);

    $this->artisan('watcher:push')->assertSuccessful();

    expect(Queue::pushed(PushBatchJob::class)->map(fn (PushBatchJob $job) => $job->delay->toDateTimeString())->all())
        ->toBe(['2026-12-09 10:00:00', '2026-12-09 10:02:30']);
});

it('does not queue the same batch again while its lease is active', function () {
    PushBatch::factory()->create();
    Queue::fake([PushBatchJob::class]);
    $this->artisan('watcher:push')->assertSuccessful();

    $this->artisan('watcher:push')->assertSuccessful();

    Queue::assertPushed(PushBatchJob::class, 1);
});

it('seals a batch that has been idle for 15 minutes', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $idle = PushBatch::factory()->unsealed()->create(['updated_at' => now()->subMinutes(15)]);
    $filling = PushBatch::factory()->unsealed()->create(['updated_at' => now()->subMinutes(14)]);
    Queue::fake([PushBatchJob::class]);

    $this->artisan('watcher:push')->assertSuccessful();

    expect($idle->fresh()->sealed_at)->not->toBeNull();
    expect($filling->fresh()->sealed_at)->toBeNull();
    Queue::assertPushed(PushBatchJob::class, fn (PushBatchJob $job) => $job->pushBatchId === $idle->id);
    Queue::assertNotPushed(PushBatchJob::class, fn (PushBatchJob $job) => $job->pushBatchId === $filling->id);
});

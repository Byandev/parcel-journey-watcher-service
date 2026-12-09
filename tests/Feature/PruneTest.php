<?php

use App\Enums\PushBatchStatus;
use App\Models\Order;
use App\Models\PushBatch;
use App\Models\Sweep;

function prune(): void
{
    test()->artisan('model:prune', ['--model' => [Order::class, PushBatch::class, Sweep::class]])->assertSuccessful();
}

it('deletes finished orders after 60 days and keeps open ones', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $expired = Order::factory()->finished(now()->subDays(60)->subMinute())->create();
    $recent = Order::factory()->finished(now()->subDays(59))->create();
    $open = Order::factory()->create(['first_seen_at' => now()->subYear()]);

    prune();

    $this->assertModelMissing($expired);
    $this->assertModelExists($recent);
    $this->assertModelExists($open);
});

it('deletes synced batches after 14 days and never deletes pending ones', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $expired = PushBatch::factory()->synced(now()->subDays(14)->subMinute())->create();
    $recent = PushBatch::factory()->synced(now()->subDays(13))->create();
    $pending = PushBatch::factory()->create(['created_at' => now()->subDays(30), 'attempts' => 40]);
    $order = Order::factory()->create(['push_batch_id' => $expired->id]);

    prune();

    $this->assertModelMissing($expired);
    $this->assertModelExists($recent);
    expect($pending->fresh()->status)->toBe(PushBatchStatus::Pending);
    expect($order->fresh()->push_batch_id)->toBeNull();
});

it('deletes sweep records after 7 days', function () {
    $this->travelTo('2026-12-09 10:00:00');
    $expired = Sweep::factory()->create(['started_at' => now()->subDays(7)->subMinute()]);
    $recent = Sweep::factory()->create(['started_at' => now()->subDays(6)]);

    prune();

    $this->assertModelMissing($expired);
    $this->assertModelExists($recent);
});

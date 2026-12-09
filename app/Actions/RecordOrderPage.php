<?php

namespace App\Actions;

use App\Enums\PancakeOrderStatus;
use App\Models\Order;
use App\Models\PushBatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Compare one page of Pancake orders with the stored fingerprints.
 *
 * New or changed orders are upserted and appended to the store's open push
 * batch in a single transaction, so a fingerprint is never saved without the
 * batch that sends it. Unchanged orders only get last_seen_at bumped.
 *
 * @phpstan-import-type OrderUpdate from PushBatch
 */
class RecordOrderPage
{
    public function __construct(
        private FingerprintOrder $fingerprintOrder,
        private BuildOrderUpdate $buildOrderUpdate,
    ) {}

    /**
     * @param  list<array<array-key, mixed>>  $pancakeOrders
     * @param  bool  $onlyShippedOrders  ignore untracked orders that are not and never were in an open status
     * @return array{seen: int, changed: int}
     */
    public function handle(string $storeId, array $pancakeOrders, CarbonImmutable $observedAt, bool $onlyShippedOrders = false): array
    {
        /** @var array<string, array{order: array<array-key, mixed>, fingerprint: string}> $incoming */
        $incoming = [];

        foreach ($pancakeOrders as $order) {
            $id = $order['id'] ?? null;

            if (! is_scalar($id)) {
                continue;
            }

            $incoming[(string) $id] = ['order' => $order, 'fingerprint' => $this->fingerprintOrder->handle($order)];
        }

        if ($incoming === []) {
            return ['seen' => 0, 'changed' => 0];
        }

        $existing = Order::query()
            ->where('store_id', $storeId)
            ->whereIn('pancake_order_id', array_map('strval', array_keys($incoming)))
            ->get(['id', 'pancake_order_id', 'fingerprint', 'finished_at'])
            ->keyBy('pancake_order_id');

        $unchangedIds = [];
        $changed = [];

        foreach ($incoming as $pancakeOrderId => $item) {
            $known = $existing->get((string) $pancakeOrderId);

            if ($known !== null && $known->fingerprint === $item['fingerprint']) {
                $unchangedIds[] = $known->id;

                continue;
            }

            if ($known === null && $onlyShippedOrders && ! $this->everShipped($item['order'])) {
                continue;
            }

            $changed[] = [
                'update' => $this->buildOrderUpdate->handle($item['order'], $item['fingerprint'], $observedAt),
                'finished_at' => $known?->finished_at,
            ];
        }

        if ($unchangedIds !== []) {
            Order::query()->whereKey($unchangedIds)->update(['last_seen_at' => $observedAt]);
        }

        if ($changed !== []) {
            DB::transaction(fn () => $this->recordChanges($storeId, $changed, $observedAt));
        }

        return ['seen' => count($incoming), 'changed' => count($changed)];
    }

    /**
     * @param  list<array{update: OrderUpdate, finished_at: CarbonImmutable|null}>  $changed
     */
    private function recordChanges(string $storeId, array $changed, CarbonImmutable $observedAt): void
    {
        $batchSize = config()->integer('watcher.push.batch_size');

        $batch = PushBatch::query()
            ->pending()
            ->unsealed()
            ->where('store_id', $storeId)
            ->oldest('id')
            ->lockForUpdate()
            ->first();

        $rows = [];

        foreach ($changed as ['update' => $update, 'finished_at' => $finishedAt]) {
            if ($batch === null || $batch->order_count >= $batchSize) {
                $batch?->forceFill(['sealed_at' => $observedAt])->save();
                $batch = $this->newBatch($storeId);
            }

            $batch->payload = [...$batch->payload, $update];
            $batch->order_count = count($batch->payload);

            $rows[] = [
                'store_id' => $storeId,
                'pancake_order_id' => $update['pancake_order_id'],
                'status' => $update['status'],
                'fingerprint' => $update['fingerprint'],
                'push_batch_id' => $batch->id,
                'first_seen_at' => $observedAt,
                'last_seen_at' => $observedAt,
                'changed_at' => $observedAt,
                'finished_at' => PancakeOrderStatus::isFinishedCode($update['status']) ? ($finishedAt ?? $observedAt) : null,
            ];
        }

        if ($batch !== null && $batch->order_count >= $batchSize) {
            $batch->sealed_at = $observedAt;
        }

        $batch?->save();

        Order::query()->upsert(
            $rows,
            ['store_id', 'pancake_order_id'],
            ['status', 'fingerprint', 'push_batch_id', 'last_seen_at', 'changed_at', 'finished_at'],
        );
    }

    private function newBatch(string $storeId): PushBatch
    {
        return PushBatch::query()->create([
            'uuid' => (string) Str::uuid(),
            'store_id' => $storeId,
            'payload' => [],
            'order_count' => 0,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $order
     */
    private function everShipped(array $order): bool
    {
        if (is_numeric($order['status'] ?? null) && PancakeOrderStatus::isOpenCode((int) $order['status'])) {
            return true;
        }

        $history = $order['status_history'] ?? [];

        foreach (is_array($history) ? $history : [] as $entry) {
            if (is_array($entry) && is_numeric($entry['status'] ?? null) && PancakeOrderStatus::isOpenCode((int) $entry['status'])) {
                return true;
            }
        }

        return false;
    }
}

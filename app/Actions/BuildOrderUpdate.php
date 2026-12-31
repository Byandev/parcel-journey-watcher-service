<?php

namespace App\Actions;

use App\Models\PushBatch;
use Carbon\CarbonInterface;

/**
 * Wrap a Pancake order for artemis-api: the order exactly as Pancake returned
 * it, with the id, status and fingerprint the watcher tracks it by and when
 * it was read.
 *
 * @phpstan-import-type OrderUpdate from PushBatch
 */
class BuildOrderUpdate
{
    /**
     * @param  array<array-key, mixed>  $order
     * @return OrderUpdate
     */
    public function handle(array $order, string $fingerprint, CarbonInterface $observedAt): array
    {
        $id = $order['id'] ?? null;

        return [
            'pancake_order_id' => is_scalar($id) ? (string) $id : '',
            'status' => is_numeric($order['status'] ?? null) ? (int) $order['status'] : -1,
            'observed_at' => $observedAt->toIso8601String(),
            'fingerprint' => $fingerprint,
            'order' => $order,
        ];
    }
}

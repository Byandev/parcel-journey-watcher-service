<?php

namespace App\Actions;

use App\Models\PushBatch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Turn a Pancake order into the order-update payload artemis-api expects.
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
        $partner = $order['partner'] ?? null;

        return [
            'pancake_order_id' => $this->stringValue($order['id'] ?? null) ?? '',
            'status' => is_numeric($order['status'] ?? null) ? (int) $order['status'] : -1,
            'tracking_number' => $this->stringValue(data_get($order, 'partner.extend_code')),
            'courier' => $this->stringValue(data_get($order, 'partner.partner_name')),
            'status_reached_at' => $this->statusReachedAt($order['status_history'] ?? null),
            'partner' => is_array($partner) ? $partner : null,
            'observed_at' => $observedAt->toIso8601String(),
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * The earliest updated_at for each status. Timestamps without an offset
     * are treated as UTC.
     *
     * @return array<int|string, string>
     */
    private function statusReachedAt(mixed $history): array
    {
        if (! is_array($history)) {
            return [];
        }

        /** @var array<int, CarbonImmutable> $earliest */
        $earliest = [];

        foreach ($history as $entry) {
            if (! is_array($entry) || ! is_numeric($entry['status'] ?? null) || ! is_string($entry['updated_at'] ?? null)) {
                continue;
            }

            try {
                $at = CarbonImmutable::parse($entry['updated_at'], 'UTC');
            } catch (Throwable) {
                continue;
            }

            $status = (int) $entry['status'];

            if (! isset($earliest[$status]) || $at->lt($earliest[$status])) {
                $earliest[$status] = $at;
            }
        }

        asort($earliest);

        return array_map(fn (CarbonImmutable $at): string => $at->utc()->toIso8601String(), $earliest);
    }

    private function stringValue(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return is_int($value) || is_float($value) ? (string) $value : null;
    }
}

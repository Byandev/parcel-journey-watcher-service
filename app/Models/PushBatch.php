<?php

namespace App\Models;

use App\Enums\PushBatchStatus;
use Carbon\CarbonImmutable;
use Database\Factories\PushBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Outbox of order updates waiting to be POSTed to artemis-api.
 *
 * @phpstan-type OrderUpdate array{
 *     pancake_order_id: string,
 *     status: int,
 *     tracking_number: string|null,
 *     courier: string|null,
 *     status_reached_at: array<int|string, string>,
 *     partner: array<array-key, mixed>|null,
 *     observed_at: string,
 *     fingerprint: string,
 * }
 *
 * @property int $id
 * @property string $uuid
 * @property string $store_id
 * @property list<OrderUpdate> $payload
 * @property int $order_count
 * @property PushBatchStatus $status
 * @property int $attempts
 * @property int|null $http_status
 * @property string|null $error
 * @property CarbonImmutable|null $sealed_at
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $synced_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class PushBatch extends Model
{
    /** @use HasFactory<PushBatchFactory> */
    use HasFactory, MassPrunable;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'store_id',
        'payload',
        'order_count',
        'status',
        'attempts',
        'http_status',
        'error',
        'sealed_at',
        'next_attempt_at',
        'synced_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
        'order_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'order_count' => 'integer',
            'status' => PushBatchStatus::class,
            'attempts' => 'integer',
            'http_status' => 'integer',
            'sealed_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', PushBatchStatus::Pending);
    }

    /**
     * Batches that are still being filled by a sweep.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unsealed(Builder $query): void
    {
        $query->whereNull('sealed_at');
    }

    /**
     * Sealed batches whose next attempt is due.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function due(Builder $query): void
    {
        $query->whereNotNull('sealed_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('next_attempt_at')
                ->orWhere('next_attempt_at', '<=', now()));
    }

    /**
     * Seal every batch the store is still filling so it can be sent.
     */
    public static function sealOpenBatchesFor(string $storeId): int
    {
        return static::query()
            ->pending()
            ->unsealed()
            ->where('store_id', $storeId)
            ->update(['sealed_at' => now()]);
    }

    /**
     * The body POSTed to artemis-api. Maps are sent as JSON objects even when
     * PHP would otherwise encode them as lists (e.g. statuses 0 and 1).
     *
     * @return array{batch_id: string, store_id: string, orders: list<array<string, mixed>>}
     */
    public function requestBody(): array
    {
        return [
            'batch_id' => $this->uuid,
            'store_id' => $this->store_id,
            'orders' => array_map(fn (array $order): array => [
                ...$order,
                'status_reached_at' => (object) $order['status_reached_at'],
                'partner' => $order['partner'] === null ? null : (object) $order['partner'],
            ], $this->payload),
        ];
    }

    /**
     * @return list<string>
     */
    public function pancakeOrderIds(): array
    {
        return array_column($this->payload, 'pancake_order_id');
    }

    /**
     * Synced batches are deleted after the configured number of days.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('status', PushBatchStatus::Synced)
            ->where('synced_at', '<=', now()->subDays(config()->integer('watcher.prune.synced_batches_after_days')));
    }
}

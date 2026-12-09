<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per watched Pancake order, used only for change detection.
 *
 * @property int $id
 * @property string $store_id
 * @property string $pancake_order_id
 * @property int $status
 * @property string $fingerprint
 * @property int|null $push_batch_id
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable $changed_at
 * @property CarbonImmutable|null $finished_at
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, MassPrunable;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id',
        'pancake_order_id',
        'status',
        'fingerprint',
        'push_batch_id',
        'first_seen_at',
        'last_seen_at',
        'changed_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'push_batch_id' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<PushBatch, $this>
     */
    public function pushBatch(): BelongsTo
    {
        return $this->belongsTo(PushBatch::class);
    }

    /**
     * Finished orders are forgotten after the configured number of days.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(
            'finished_at',
            '<=',
            now()->subDays(config()->integer('watcher.prune.finished_orders_after_days')),
        );
    }
}

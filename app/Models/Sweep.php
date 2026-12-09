<?php

namespace App\Models;

use App\Enums\SweepKind;
use App\Enums\SweepStatus;
use Carbon\CarbonImmutable;
use Database\Factories\SweepFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One fetch window of a sweep, for monitoring and resuming.
 *
 * @property int $id
 * @property string $store_id
 * @property SweepKind $kind
 * @property list<int> $statuses
 * @property CarbonImmutable $window_from
 * @property CarbonImmutable $window_to
 * @property int $last_page
 * @property int $orders_seen
 * @property int $orders_changed
 * @property SweepStatus $status
 * @property string|null $error
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 */
class Sweep extends Model
{
    /** @use HasFactory<SweepFactory> */
    use HasFactory, MassPrunable;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'store_id',
        'kind',
        'statuses',
        'window_from',
        'window_to',
        'last_page',
        'orders_seen',
        'orders_changed',
        'status',
        'error',
        'started_at',
        'finished_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'last_page' => 0,
        'orders_seen' => 0,
        'orders_changed' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SweepKind::class,
            'statuses' => 'array',
            'window_from' => 'immutable_datetime',
            'window_to' => 'immutable_datetime',
            'last_page' => 'integer',
            'orders_seen' => 'integer',
            'orders_changed' => 'integer',
            'status' => SweepStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /**
     * Sweep records are deleted after the configured number of days.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(
            'started_at',
            '<=',
            now()->subDays(config()->integer('watcher.prune.sweeps_after_days')),
        );
    }
}

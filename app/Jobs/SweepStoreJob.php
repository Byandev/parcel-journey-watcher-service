<?php

namespace App\Jobs;

use App\Actions\RecordOrderPage;
use App\Clients\ArtemisApiClient;
use App\Clients\PancakeClient;
use App\Data\PancakeStore;
use App\Enums\PancakeOrderStatus;
use App\Enums\SweepKind;
use App\Enums\SweepStatus;
use App\Exceptions\PancakeApiKeyRejected;
use App\Models\PushBatch;
use App\Models\Sweep;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Sweep one store's orders for one kind and record what changed.
 *
 * Only the store_id is serialized; the API key is looked up when the job
 * runs. Each fetch window gets a sweeps row so a failed run can resume.
 *
 * @phpstan-type Window array{statuses: list<int>, update_status: string, from: CarbonImmutable, to: CarbonImmutable}
 */
class SweepStoreJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(
        public string $storeId,
        public SweepKind $kind,
        public CarbonImmutable $runStartedAt,
    ) {
        $this->onQueue('sweeps');
        $this->tries = config()->integer('watcher.sweep.tries');
        $this->timeout = config()->integer('watcher.sweep.job_timeout_seconds');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return array_values(array_map(fn (mixed $seconds): int => is_numeric($seconds) ? (int) $seconds : 60, config()->array('watcher.sweep.retry_backoff_seconds')));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("sweep:{$this->storeId}:{$this->kind->value}"))
                ->dontRelease()
                ->expireAfter(config()->integer('watcher.sweep.overlap_lock_seconds')),
        ];
    }

    public function handle(ArtemisApiClient $artemis, PancakeClient $pancake, RecordOrderPage $recordOrderPage): void
    {
        $store = $artemis->store($this->storeId);

        if ($store === null) {
            Log::warning('Sweep skipped: artemis-api no longer lists the store.', $this->logContext());

            return;
        }

        try {
            foreach ($this->windows() as $window) {
                $this->sweepWindow($store, $window, $pancake, $recordOrderPage);
            }
        } catch (PancakeApiKeyRejected) {
            Log::warning('Sweep skipped: Pancake rejected the store API key (HTTP 403).', [
                ...$this->logContext(),
                'pancake_shop_id' => $store->pancakeShopId,
            ]);
        } finally {
            PushBatch::sealOpenBatchesFor($this->storeId);
        }
    }

    /**
     * @param  Window  $window
     */
    private function sweepWindow(PancakeStore $store, array $window, PancakeClient $pancake, RecordOrderPage $recordOrderPage): void
    {
        $sweep = $this->sweepFor($window);

        if ($sweep === null) {
            return;
        }

        try {
            $page = $sweep->last_page + 1;

            do {
                $result = $pancake->orders($store, $window['statuses'], $window['update_status'], $window['from'], $window['to'], $page);

                $counts = $recordOrderPage->handle(
                    $this->storeId,
                    $result['orders'],
                    CarbonImmutable::now(),
                    onlyShippedOrders: $this->kind !== SweepKind::Shipped,
                );

                $sweep->update([
                    'last_page' => $page,
                    'orders_seen' => $sweep->orders_seen + $counts['seen'],
                    'orders_changed' => $sweep->orders_changed + $counts['changed'],
                ]);

                $page++;
            } while ($page <= $result['total_pages']);

            $sweep->update(['status' => SweepStatus::Done, 'finished_at' => now()]);
        } catch (Throwable $exception) {
            $sweep->update([
                'status' => SweepStatus::Failed,
                'error' => Str::limit($exception->getMessage(), 1000),
                'finished_at' => now(),
            ]);

            throw $exception;
        }
    }

    /**
     * The sweeps row to work on: null when this run already finished the
     * window, a recent failed or interrupted row to resume, or a new row.
     *
     * @param  Window  $window
     */
    private function sweepFor(array $window): ?Sweep
    {
        $previous = Sweep::query()
            ->where('store_id', $this->storeId)
            ->where('kind', $this->kind)
            ->where('window_from', $window['from'])
            ->where('started_at', '>=', $this->runStartedAt->subHours(config()->integer('watcher.sweep.resume_within_hours')))
            ->latest('id')
            ->get()
            ->first(fn (Sweep $sweep): bool => $sweep->statuses === $window['statuses']);

        if ($previous?->status === SweepStatus::Done && $previous->started_at->gte($this->runStartedAt)) {
            return null;
        }

        if ($previous !== null && $previous->status !== SweepStatus::Done) {
            $previous->update([
                'status' => SweepStatus::Running,
                'window_to' => $window['to'],
                'error' => null,
                'finished_at' => null,
            ]);

            return $previous;
        }

        return Sweep::query()->create([
            'store_id' => $this->storeId,
            'kind' => $this->kind,
            'statuses' => $window['statuses'],
            'window_from' => $window['from'],
            'window_to' => $window['to'],
            'status' => SweepStatus::Running,
            'started_at' => now(),
        ]);
    }

    /**
     * Shipped: open statuses by inserted_at, in monthly windows from
     * WATCHER_WATCH_FROM. Updated: open and finished statuses by updated_at
     * over the updated lookback. Finished: one window per finished status
     * covering the lookback, filtered by when the order reached that status.
     *
     * @return list<Window>
     */
    public function windows(): array
    {
        if ($this->kind === SweepKind::Updated) {
            return [[
                'statuses' => PancakeOrderStatus::codes([...PancakeOrderStatus::open(), ...PancakeOrderStatus::finished()]),
                'update_status' => 'updated_at',
                'from' => $this->runStartedAt->subDays(config()->integer('watcher.updated_lookback_days')),
                'to' => $this->runStartedAt,
            ]];
        }

        if ($this->kind === SweepKind::Finished) {
            $from = $this->runStartedAt->subDays(config()->integer('watcher.finished_lookback_days'));

            return array_map(fn (PancakeOrderStatus $status): array => [
                'statuses' => [$status->value],
                'update_status' => (string) $status->value,
                'from' => $from,
                'to' => $this->runStartedAt,
            ], PancakeOrderStatus::finished());
        }

        $watchFrom = config('watcher.watch_from');

        if (! is_string($watchFrom) || $watchFrom === '') {
            throw new LogicException('WATCHER_WATCH_FROM must be set for the shipped sweep.');
        }

        $statuses = PancakeOrderStatus::codes(PancakeOrderStatus::open());
        $windows = [];
        $from = CarbonImmutable::parse($watchFrom, 'UTC');

        while ($from->lt($this->runStartedAt)) {
            $nextMonth = $from->startOfMonth()->addMonth();

            $windows[] = [
                'statuses' => $statuses,
                'update_status' => 'inserted_at',
                'from' => $from,
                'to' => $nextMonth->lt($this->runStartedAt) ? $nextMonth->subSecond() : $this->runStartedAt,
            ];

            $from = $nextMonth;
        }

        return $windows;
    }

    /**
     * @return array<string, string>
     */
    private function logContext(): array
    {
        return ['store_id' => $this->storeId, 'kind' => $this->kind->value];
    }
}

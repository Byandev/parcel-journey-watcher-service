<?php

namespace App\Jobs;

use App\Clients\ArtemisApiClient;
use App\Enums\PushBatchStatus;
use App\Exceptions\ArtemisRequestFailed;
use App\Models\PushBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * POST one push batch to artemis-api. Retries are driven by the batch row
 * (attempts / next_attempt_at), never by the queue, and a batch is never
 * dropped: it stays pending until artemis-api answers 200.
 */
class PushBatchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $pushBatchId)
    {
        $this->onQueue('pushes');
        $this->timeout = config()->integer('watcher.push.job_timeout_seconds');
    }

    public function handle(ArtemisApiClient $artemis): void
    {
        $batch = PushBatch::query()->find($this->pushBatchId);

        if ($batch === null || $batch->status !== PushBatchStatus::Pending || $batch->sealed_at === null) {
            return;
        }

        if (config()->boolean('watcher.dry_run')) {
            $this->logDryRun($batch);

            return;
        }

        try {
            $response = $artemis->pushOrderUpdates($batch->requestBody());
        } catch (ConnectionException|ArtemisRequestFailed $exception) {
            $this->recordFailure($batch, null, $exception->getMessage());

            return;
        }

        if ($response->status() === 200) {
            $batch->update([
                'status' => PushBatchStatus::Synced,
                'synced_at' => now(),
                'http_status' => 200,
                'error' => null,
                'next_attempt_at' => null,
            ]);

            return;
        }

        $this->recordFailure($batch, $response->status(), $response->body());
    }

    private function recordFailure(PushBatch $batch, ?int $httpStatus, string $error): void
    {
        $attempts = $batch->attempts + 1;

        $delay = min(
            config()->integer('watcher.push.backoff_base_seconds') * (2 ** ($attempts - 1)),
            config()->integer('watcher.push.backoff_max_seconds'),
        );

        $batch->update([
            'attempts' => $attempts,
            'http_status' => $httpStatus,
            'error' => Str::limit($error, 1000),
            'next_attempt_at' => now()->addSeconds($delay),
        ]);

        if ($attempts >= config()->integer('watcher.push.warn_after_attempts')) {
            Log::warning('Push batch keeps failing.', [
                'push_batch_id' => $batch->id,
                'batch_id' => $batch->uuid,
                'store_id' => $batch->store_id,
                'attempts' => $attempts,
                'http_status' => $httpStatus,
            ]);
        }
    }

    /**
     * Dry run: log the batch and leave it pending. The next attempt is pushed
     * out by the lease so the batch is not logged again every minute.
     */
    private function logDryRun(PushBatch $batch): void
    {
        Log::info('[dry-run] Push batch not sent.', [
            'batch_id' => $batch->uuid,
            'store_id' => $batch->store_id,
            'order_count' => $batch->order_count,
            'pancake_order_ids' => $batch->pancakeOrderIds(),
        ]);

        $batch->update([
            'next_attempt_at' => now()->addSeconds(config()->integer('watcher.push.lease_seconds')),
        ]);
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\PushBatchJob;
use App\Models\PushBatch;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('watcher:push')]
#[Description('Queue the due push batches, oldest first, spread until the next scheduled run')]
class DispatchPushesCommand extends Command
{
    public function handle(): int
    {
        $this->sealIdleBatches();

        $windowSeconds = config()->integer('watcher.push.every_minutes') * 60;

        $batchIds = PushBatch::query()
            ->pending()
            ->due()
            ->orderBy('id')
            ->limit(config()->integer('watcher.push.per_minute') * config()->integer('watcher.push.every_minutes'))
            ->get(['id'])
            ->map(fn (PushBatch $batch): int => $batch->id)
            ->all();

        if ($batchIds === []) {
            return self::SUCCESS;
        }

        PushBatch::query()->whereKey($batchIds)->update([
            'next_attempt_at' => now()->addSeconds($windowSeconds + config()->integer('watcher.push.lease_seconds')),
        ]);

        $spacing = $windowSeconds / count($batchIds);

        foreach (array_values($batchIds) as $index => $batchId) {
            PushBatchJob::dispatch($batchId)->delay(now()->addMilliseconds((int) round($index * $spacing * 1000)));
        }

        $this->info(sprintf('Queued %d push batch(es).', count($batchIds)));

        return self::SUCCESS;
    }

    /**
     * Seal batches left open by a sweep that crashed or was killed.
     */
    private function sealIdleBatches(): void
    {
        PushBatch::query()
            ->pending()
            ->unsealed()
            ->where('updated_at', '<=', now()->subMinutes(config()->integer('watcher.push.seal_idle_minutes')))
            ->update(['sealed_at' => now()]);
    }
}

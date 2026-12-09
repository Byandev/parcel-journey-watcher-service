<?php

namespace App\Console\Commands;

use App\Clients\ArtemisApiClient;
use App\Enums\SweepKind;
use App\Jobs\SweepStoreJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('watcher:sweep {kind : shipped, updated or finished} {--store=* : Only sweep these artemis store ids}')]
#[Description('Fetch the stores from artemis-api and queue one sweep job per store')]
class DispatchSweepsCommand extends Command
{
    public function handle(ArtemisApiClient $artemis): int
    {
        $kind = SweepKind::tryFrom((string) $this->argument('kind'));

        if ($kind === null) {
            $this->error('The kind must be "shipped", "updated" or "finished".');

            return self::INVALID;
        }

        if ($kind === SweepKind::Shipped && blank(config('watcher.watch_from'))) {
            $this->error('WATCHER_WATCH_FROM must be set for the shipped sweep.');

            return self::FAILURE;
        }

        $stores = $artemis->fetchStores();

        /** @var list<string> $only */
        $only = array_filter((array) $this->option('store'), 'is_string');

        if ($only !== []) {
            $stores = array_intersect_key($stores, array_flip($only));
        }

        $runStartedAt = CarbonImmutable::now();

        foreach ($stores as $store) {
            SweepStoreJob::dispatch($store->storeId, $kind, $runStartedAt);
        }

        $this->info(sprintf('Queued %d %s sweep(s).', count($stores), $kind->value));

        return self::SUCCESS;
    }
}

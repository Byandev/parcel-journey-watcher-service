<?php

use App\Models\Order;
use App\Models\PushBatch;
use App\Models\Sweep;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Sweeps
|--------------------------------------------------------------------------
|
| One sweep per hour in app.schedule_timezone: the full shipped sweep at
| watcher.sweep.shipped_hours (default 9am, 11am, 1pm) and the updated_at
| sweep at every other hour.
|
*/

/** @var list<int> $shippedHours */
$shippedHours = config()->array('watcher.sweep.shipped_hours');
$updatedHours = array_values(array_diff(range(0, 23), $shippedHours));

if ($shippedHours !== []) {
    Schedule::command('watcher:sweep shipped')
        ->cron('0 '.implode(',', $shippedHours).' * * *')
        ->withoutOverlapping()
        ->onOneServer();
}

if ($updatedHours !== []) {
    Schedule::command('watcher:sweep updated')
        ->cron('0 '.implode(',', $updatedHours).' * * *')
        ->withoutOverlapping()
        ->onOneServer();
}

Schedule::command('watcher:sweep finished')
    ->cron(config()->string('watcher.sweep.finished_cron'))
    ->withoutOverlapping()
    ->onOneServer();

/*
|--------------------------------------------------------------------------
| Pushes and Maintenance
|--------------------------------------------------------------------------
*/

Schedule::command('watcher:push')
    ->cron('*/'.config()->integer('watcher.push.every_minutes').' * * * *')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('model:prune', ['--model' => [Order::class, PushBatch::class, Sweep::class]])
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

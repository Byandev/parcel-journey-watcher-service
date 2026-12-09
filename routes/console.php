<?php

use App\Models\Order;
use App\Models\PushBatch;
use App\Models\Sweep;
use Illuminate\Support\Facades\Schedule;

Schedule::command('watcher:sweep shipped')
    ->cron(config()->string('watcher.sweep.shipped_cron'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('watcher:sweep finished')
    ->cron(config()->string('watcher.sweep.finished_cron'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('watcher:push')
    ->everyMinute()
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

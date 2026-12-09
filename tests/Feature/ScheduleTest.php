<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

/**
 * The watcher:sweep commands due at the current time.
 *
 * @return list<string>
 */
function dueSweeps(): array
{
    app(Kernel::class)->bootstrap();

    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains((string) $event->command, 'watcher:sweep') && $event->isDue(app()))
        ->map(fn (Event $event) => trim(str($event->command)->after('watcher:sweep')->replace("'", '')->toString()))
        ->values()
        ->all();
}

it('runs the full shipped sweep at 9am, 11am and 1pm Manila time', function (string $utc) {
    $this->travelTo($utc);

    expect(dueSweeps())->toBe(['shipped']);
})->with([
    '9am' => ['2026-12-09 01:00:00'],
    '11am' => ['2026-12-09 03:00:00'],
    '1pm' => ['2026-12-09 05:00:00'],
]);

it('runs the updated_at sweep at every other hour', function (string $utc) {
    $this->travelTo($utc);

    expect(dueSweeps())->toBe(['updated']);
})->with([
    'midnight' => ['2026-12-08 16:00:00'],
    '10am' => ['2026-12-09 02:00:00'],
    '12pm' => ['2026-12-09 04:00:00'],
    '2pm' => ['2026-12-09 06:00:00'],
    '11pm' => ['2026-12-09 15:00:00'],
]);

it('runs the finished sweep at half past every second hour', function () {
    $this->travelTo('2026-12-09 02:30:00');

    expect(dueSweeps())->toBe(['finished']);
});

it('queues pushes every 5 minutes by default', function () {
    app(Kernel::class)->bootstrap();

    $push = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains((string) $event->command, 'watcher:push'));

    expect($push?->expression)->toBe('*/5 * * * *');
});

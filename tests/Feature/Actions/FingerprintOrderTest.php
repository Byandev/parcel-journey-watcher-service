<?php

use App\Actions\FingerprintOrder;

it('gives the same fingerprint when JSON keys are reordered', function () {
    $order = pancakeOrder();
    $reordered = [
        'status_history' => array_map(fn (array $entry): array => array_reverse($entry, true), $order['status_history']),
        'partner' => array_reverse($order['partner'], true),
        'status' => $order['status'],
        'id' => $order['id'],
    ];

    $fingerprint = app(FingerprintOrder::class)->handle($order);

    expect(app(FingerprintOrder::class)->handle($reordered))->toBe($fingerprint);
});

it('changes the fingerprint when a watched field changes', function (array $change) {
    $order = pancakeOrder();

    $fingerprint = app(FingerprintOrder::class)->handle($order);

    expect(app(FingerprintOrder::class)->handle(array_replace_recursive($order, $change)))->not->toBe($fingerprint);
})->with([
    'tracking number' => [['partner' => ['extend_code' => 'JT0000000002']]],
    'courier' => [['partner' => ['partner_name' => 'Flash Express']]],
    'status' => [['status' => 4]],
    'status history' => [['status_history' => [4 => ['status' => 4, 'updated_at' => '2026-12-05T08:00:00']]]],
]);

it('ignores fields that are not watched', function () {
    $order = pancakeOrder();

    $fingerprint = app(FingerprintOrder::class)->handle($order);

    expect(app(FingerprintOrder::class)->handle([...$order, 'note' => 'Call before delivery']))->toBe($fingerprint);
});

it('returns a sha1 hash', function () {
    expect(app(FingerprintOrder::class)->handle(pancakeOrder()))->toMatch('/^[0-9a-f]{40}$/');
});

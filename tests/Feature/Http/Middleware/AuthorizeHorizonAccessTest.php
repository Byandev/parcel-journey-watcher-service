<?php

function basicAuth(string $username, string $password): array
{
    return ['PHP_AUTH_USER' => $username, 'PHP_AUTH_PW' => $password];
}

it('returns 403 when neither basic auth nor an IP allowlist is configured', function () {
    $response = $this->get('/horizon', basicAuth('ops', 'secret'));

    $response->assertForbidden();
});

it('returns 401 with a basic-auth challenge when credentials are missing or wrong', function (array $server) {
    config(['watcher.horizon.username' => 'ops', 'watcher.horizon.password' => 'secret']);

    $response = $this->call('GET', '/horizon', server: $server);

    $response->assertUnauthorized();
    $response->assertHeader('WWW-Authenticate', 'Basic realm="Horizon"');
})->with([
    'missing' => [[]],
    'wrong password' => [basicAuth('ops', 'wrong')],
]);

it('opens the dashboard with the configured credentials', function () {
    config(['watcher.horizon.username' => 'ops', 'watcher.horizon.password' => 'secret']);

    $response = $this->get('/horizon', basicAuth('ops', 'secret'));

    $response->assertOk();
});

it('returns 403 for an IP outside the allowlist even with valid credentials', function () {
    config([
        'watcher.horizon.username' => 'ops',
        'watcher.horizon.password' => 'secret',
        'watcher.horizon.allowed_ips' => ['10.0.0.0/8'],
    ]);

    $response = $this->call('GET', '/horizon', server: [...basicAuth('ops', 'secret'), 'REMOTE_ADDR' => '203.0.113.9']);

    $response->assertForbidden();
});

it('opens the dashboard for an allowlisted IP when only the allowlist is configured', function () {
    config(['watcher.horizon.allowed_ips' => ['10.0.0.0/8']]);

    $response = $this->call('GET', '/horizon', server: ['REMOTE_ADDR' => '10.1.2.3']);

    $response->assertOk();
});

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Watching
    |--------------------------------------------------------------------------
    |
    | The shipped sweep covers every open order inserted from "watch_from"
    | until now in monthly windows. The updated sweep refetches open and
    | finished orders whose updated_at falls in the last
    | "updated_lookback_days". The finished sweep looks back
    | "finished_lookback_days" for orders that reached a finished status,
    | which catches final updates when Pancake does not bump updated_at.
    | In dry-run mode batches are only logged and never POSTed.
    |
    */

    'watch_from' => env('WATCHER_WATCH_FROM') ?: null,

    'updated_lookback_days' => (int) (env('WATCHER_UPDATED_LOOKBACK_DAYS') ?: 3),

    'finished_lookback_days' => (int) (env('WATCHER_FINISHED_LOOKBACK_DAYS') ?: 3),

    'dry_run' => filter_var(env('WATCHER_DRY_RUN', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Fingerprint
    |--------------------------------------------------------------------------
    |
    | Dot paths into the Pancake order that are hashed to detect a change.
    |
    */

    'fingerprint_fields' => [
        'status',
        'partner.extend_code',
        'partner.partner_name',
        'partner',
        'status_history',
    ],

    /*
    |--------------------------------------------------------------------------
    | artemis-api
    |--------------------------------------------------------------------------
    */

    'artemis' => [
        'url' => env('ARTEMIS_API_URL'),
        'token_path' => '/oauth/token',
        'stores_path' => '/api/v1/erp/order-monitor/stores',
        'order_updates_path' => '/api/v1/erp/order-monitor/order-updates',
        'client_id' => env('ARTEMIS_CLIENT_ID'),
        'client_secret' => env('ARTEMIS_CLIENT_SECRET'),
        'scope' => 'order-monitor',
        'connect_timeout' => (int) (env('ARTEMIS_CONNECT_TIMEOUT') ?: 5),
        'timeout' => (int) (env('ARTEMIS_TIMEOUT') ?: 30),
        'token_expiry_margin_seconds' => 60,
        'stores_cache_ttl_seconds' => 600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pancake POS
    |--------------------------------------------------------------------------
    |
    | "rate_limit" throttles requests per Pancake shop. "retry_delays_ms" is
    | the backoff used on 429, 5xx and connection errors.
    |
    */

    'pancake' => [
        'url' => env('PANCAKE_API_URL') ?: 'https://pos.pages.fm/api/v1',
        'connect_timeout' => (int) (env('PANCAKE_CONNECT_TIMEOUT') ?: 5),
        'timeout' => (int) (env('PANCAKE_TIMEOUT') ?: 30),
        'page_size' => 100,
        'rate_limit' => [
            'max_requests' => (int) (env('PANCAKE_RATE_LIMIT_MAX_REQUESTS') ?: 60),
            'per_seconds' => (int) (env('PANCAKE_RATE_LIMIT_PER_SECONDS') ?: 60),
        ],
        'retry_delays_ms' => [1000, 5000, 15000],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sweeps
    |--------------------------------------------------------------------------
    |
    | Every hour runs one sweep, in app.schedule_timezone: the full shipped
    | sweep at "shipped_hours" and the updated sweep at every other hour.
    | Keep job_timeout_seconds < the Horizon "sweeps" supervisor timeout <
    | REDIS_QUEUE_RETRY_AFTER. A failed or interrupted window is resumed from
    | its last page when the next attempt starts within resume_within_hours.
    |
    */

    'sweep' => [
        'shipped_hours' => array_values(array_map(
            'intval',
            array_filter(
                explode(',', (string) (env('WATCHER_SHIPPED_SWEEP_HOURS') ?: '9,11,13')),
                fn (string $hour): bool => is_numeric(trim($hour)),
            ),
        )),
        'finished_cron' => env('WATCHER_FINISHED_SWEEP_CRON') ?: '30 */2 * * *',
        'job_timeout_seconds' => 7000,
        'tries' => 3,
        'retry_backoff_seconds' => [60, 300],
        'overlap_lock_seconds' => 7200,
        'resume_within_hours' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pushes
    |--------------------------------------------------------------------------
    |
    | A batch is sent once it is sealed: when full (batch_size orders, 1 to
    | 500, artemis-api's limit), when its sweep ends, or after it has been
    | idle for seal_idle_minutes. Failed sends back off exponentially
    | (base * 2^(attempts - 1)) up to backoff_max_seconds.
    |
    */

    'push' => [
        'batch_size' => min(500, max(1, (int) (env('WATCHER_PUSH_BATCH_SIZE') ?: 100))),
        'every_minutes' => (int) (env('WATCHER_PUSH_EVERY_MINUTES') ?: 5),
        'per_minute' => (int) (env('WATCHER_PUSH_PER_MINUTE') ?: 60),
        'lease_seconds' => 300,
        'seal_idle_minutes' => 15,
        'backoff_base_seconds' => 30,
        'backoff_max_seconds' => 3600,
        'warn_after_attempts' => 10,
        'job_timeout_seconds' => 80,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pruning
    |--------------------------------------------------------------------------
    */

    'prune' => [
        'finished_orders_after_days' => 60,
        'synced_batches_after_days' => 14,
        'sweeps_after_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Horizon Dashboard Access
    |--------------------------------------------------------------------------
    |
    | Basic auth and/or an IP allowlist (comma separated). When both are set
    | both must pass. When neither is set the dashboard is closed.
    |
    */

    'horizon' => [
        'username' => env('HORIZON_BASIC_AUTH_USERNAME'),
        'password' => env('HORIZON_BASIC_AUTH_PASSWORD'),
        'allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('HORIZON_ALLOWED_IPS', '')),
        ))),
    ],

];

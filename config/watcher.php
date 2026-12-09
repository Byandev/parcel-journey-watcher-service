<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Watching
    |--------------------------------------------------------------------------
    |
    | The shipped sweep covers orders inserted from "watch_from" until now in
    | monthly windows. The finished sweep looks back "finished_lookback_days"
    | for orders that reached a finished status. In dry-run mode batches are
    | only logged and never POSTed to artemis-api.
    |
    */

    'watch_from' => env('WATCHER_WATCH_FROM') ?: null,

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
    | Keep job_timeout_seconds < the Horizon "sweeps" supervisor timeout <
    | REDIS_QUEUE_RETRY_AFTER. A failed or interrupted window is resumed from
    | its last page when the next attempt starts within resume_within_hours.
    |
    */

    'sweep' => [
        'shipped_cron' => env('WATCHER_SHIPPED_SWEEP_CRON') ?: '0 */2 * * *',
        'finished_cron' => env('WATCHER_FINISHED_SWEEP_CRON') ?: '0 1-23/2 * * *',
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
    | A batch is sent once it is sealed: when full, when its sweep ends, or
    | after it has been idle for seal_idle_minutes. Failed sends back off
    | exponentially (base * 2^(attempts - 1)) up to backoff_max_seconds.
    |
    */

    'push' => [
        'batch_size' => 100,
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

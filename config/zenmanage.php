<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Environment Token
    |--------------------------------------------------------------------------
    |
    | Your Zenmanage environment token. Get this from your Zenmanage dashboard.
    |
    */
    'environment_token' => env('ZENMANAGE_ENVIRONMENT_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Cache TTL
    |--------------------------------------------------------------------------
    |
    | How long (in seconds) to use feature flag rules before they are loaded
    | again. Default is 3600 (1 hour). Queue workers and Octane apps load them
    | again after this time too. With 0, they keep the rules until a refresh or
    | a restart, and every PHP-FPM request asks the API.
    |
    */
    'cache_ttl' => env('ZENMANAGE_CACHE_TTL', 3600),

    /*
    |--------------------------------------------------------------------------
    | Cache Backend
    |--------------------------------------------------------------------------
    |
    | Where the rules are kept. Options: 'memory', 'filesystem', 'null'
    | - memory: In the PHP process (default). Under PHP-FPM that is for one
    |   request, so while the API can't be reached, every request asks it, waits
    |   for it, serves your defaults and logs a warning.
    | - filesystem: On disk, where requests share them (recommended for
    |   production). While the API can't be reached, flags keep their values, and
    |   after each failed load no request asks for 30 seconds. In return, a change
    |   reaches your app within the cache TTL, or at once with the webhook below.
    | - null: Nowhere, for testing
    |
    */
    'cache_backend' => env('ZENMANAGE_CACHE_BACKEND', 'memory'),

    /*
    |--------------------------------------------------------------------------
    | Cache Directory
    |--------------------------------------------------------------------------
    |
    | Directory for filesystem cache. Required if cache_backend is 'filesystem'.
    | Defaults to storage/framework/cache/zenmanage
    |
    */
    'cache_directory' => env('ZENMANAGE_CACHE_DIRECTORY', storage_path('framework/cache/zenmanage')),

    /*
    |--------------------------------------------------------------------------
    | Usage Reporting
    |--------------------------------------------------------------------------
    |
    | Enable automatic usage tracking to see which flags are being used in production.
    |
    */
    'enable_usage_reporting' => env('ZENMANAGE_ENABLE_USAGE_REPORTING', true),

    /*
    |--------------------------------------------------------------------------
    | API Endpoint
    |--------------------------------------------------------------------------
    |
    | The Zenmanage API endpoint. You typically don't need to change this.
    |
    */
    'api_endpoint' => env('ZENMANAGE_API_ENDPOINT', 'https://api.zenmanage.com'),

    /*
    |--------------------------------------------------------------------------
    | Webhook
    |--------------------------------------------------------------------------
    |
    | When enabled, the package registers a route that a Zenmanage environment
    | webhook can call to immediately refresh cached flag rules instead of
    | waiting for the cache TTL to lapse. Disabled by default — set `enabled`
    | to true and configure a webhook in your Zenmanage dashboard pointing at
    | this app's `path` to turn it on.
    |
    | Under PHP-FPM this needs the 'filesystem' cache. Under Octane and in queue
    | workers it refreshes the worker that gets the call, and the cache. The
    | other workers follow when their own cache TTL is over.
    |
    | `secret` should match the signing secret shown when you create the
    | webhook (prefixed `whsec_`) so incoming requests can be verified via
    | the `X-Zenmanage-Signature` header. Requests are rejected unless a
    | secret is configured.
    |
    */
    'webhook' => [
        'enabled' => env('ZENMANAGE_WEBHOOK_ENABLED', false),
        'path' => env('ZENMANAGE_WEBHOOK_PATH', 'zenmanage/webhook'),
        'secret' => env('ZENMANAGE_WEBHOOK_SECRET'),
    ],
];

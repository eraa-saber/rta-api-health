<?php

return [

    // Master switch. When false nothing is scheduled (handy for local dev).
    'enabled' => env('API_HEALTH_ENABLED', true),

    /*
    | How often the checks run. Either a cron expression ("*\/30 * * * *") or one of:
    | everyMinute, everyFiveMinutes, everyTenMinutes, everyFifteenMinutes,
    | everyThirtyMinutes, hourly, everyTwoHours, everySixHours, daily.
    */
    'schedule' => env('API_HEALTH_SCHEDULE', 'hourly'),

    // Inherited by every monitor unless the monitor sets its own value.
    'defaults' => [
        'timeout' => env('API_HEALTH_TIMEOUT', 10), // seconds
        'verify_ssl' => env('API_HEALTH_VERIFY_SSL', true),
    ],

    /*
    | Each key is the monitor name (letters, digits, "_", "-", "."; max 100 chars).
    | Only "url" is required. Full reference:
    |
    | 'payments' => [
    |     'url' => env('PAYMENTS_URL').'/status',
    |     'method' => 'GET',                     // GET, POST, PUT, PATCH, DELETE, HEAD
    |     'timeout' => 10,
    |     'headers' => ['X-Api-Key' => env('PAYMENTS_KEY')],
    |     'query' => ['lang' => 'en'],
    |     'body' => ['ping' => true],            // array (sent as json/form) or raw string
    |     'body_format' => 'json',               // json | form
    |     'verify_ssl' => true,
    |     'auth' => [                            // optional
    |         'type' => 'oauth2_client_credentials', // bearer | basic | oauth2_client_credentials
    |         'token_url' => env('PAYMENTS_TOKEN_URL'),
    |         'client_id' => env('PAYMENTS_CLIENT_ID'),
    |         'client_secret' => env('PAYMENTS_CLIENT_SECRET'),
    |         'scope' => null,
    |     ],
    |
    |     // Expectations (all must pass, otherwise the API is "down"):
    |     'expected_status' => 200,              // int or list; default any 2xx
    |     'body_contains' => null,               // string or list of strings
    |     'json' => [                            // dot path => expected value or operator
    |         'status' => 'success',
    |         'data.items' => ['not_empty'],     // ['exists'] ['missing'] ['not_empty'] ['in', [..]]
    |     ],
    |     'checker' => null,                     // class implementing Rta\ApiHealth\ResponseChecker
    |
    |     'mask' => ['pin'],                     // extra param/header names to hide in stored errors
    | ],
    */
    'monitors' => [
        //
    ],

    // Who gets the "went down" / "recovered" emails (comma separated in .env).
    'notify' => [
        'mail' => array_values(array_filter(array_map('trim', explode(',', (string) env('API_HEALTH_MAIL_TO', ''))))),
    ],
];

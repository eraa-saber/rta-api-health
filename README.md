# rta/api-health

Simple health monitoring for the external APIs a Laravel app depends on (SMS, payments, maps, government APIs...).

- Checks each API on a schedule. It registers itself in the Laravel scheduler, so you don't touch `Kernel.php`.
- Sends **one email when an API goes down** and **one when it recovers** (with the downtime), never one per failed check.
- Writes a row to `api_health_logs` **only when the status changes**, so the table stays tiny.
- Lets your code ask `Health::isUp('sms')` without making an HTTP call.

## Requirements

- PHP 8.1+
- Laravel 9, 10, 11, 12 or 13
- SQL Server, MySQL, PostgreSQL or SQLite
- The Laravel scheduler cron (`* * * * * php artisan schedule:run`)

## Install

```bash
composer require rta/api-health
php artisan vendor:publish --tag=api-health-config
php artisan migrate
```

`.env`:

```dotenv
API_HEALTH_MAIL_TO=dev@company.com,lead@company.com
API_HEALTH_SCHEDULE=hourly        # or everyThirtyMinutes, daily, or a cron like "*/15 * * * *"
API_HEALTH_ENABLED=true           # false = nothing is scheduled (local dev)
```

## Configure the APIs

Each monitor is one entry under `monitors` in `config/api-health.php`. Only `url` is required. The published file documents every option.

```php
'monitors' => [

    // plain check: any 2xx = up
    'payments' => [
        'url' => env('PAYMENTS_URL').'/status',
    ],

    // OAuth token + POST body + JSON rules
    'emc_map' => [
        'url' => env('EMC_MAP_URL'),
        'method' => 'POST',
        'verify_ssl' => false, // internal self-signed certificate
        'auth' => [
            'type' => 'oauth2_client_credentials',
            'token_url' => env('EMC_TOKEN_URL'),
            'client_id' => env('EMC_CLIENT_ID'),
            'client_secret' => env('EMC_CLIENT_SECRET'),
        ],
        'body' => ['GetEMCMapData' => [/* ... */]],
        'json' => [
            'Message.Header.responseCode' => '200',
            'Message.Data.Error' => ['missing'],
            'Message.Data.emcMapOutput' => ['not_empty'],
        ],
    ],

    // custom rule in a class (see below)
    'sms' => [
        'url' => env('SMS_BASE_URL').'/CheckCredit',
        'query' => ['username' => env('SMS_USERNAME'), 'password' => env('SMS_PASSWORD')],
        'checker' => \App\Health\SmsCreditChecker::class,
    ],
],
```

An API is **down** when the request fails (timeout, DNS, SSL, connection refused, auth/token failure) or when any rule fails:

| Option | Meaning |
|---|---|
| `expected_status` | int or list; default any 2xx |
| `body_contains` | string or list of strings that must appear in the body |
| `json` | `dot.path => value`, or an operator: `['exists']`, `['missing']`, `['not_empty']`, `['in', [...]]` |
| `checker` | a class implementing `ResponseChecker`, for rules the config can't express |

Passwords, tokens and secrets are masked (`***`) in everything that gets stored or emailed. Use `mask` to add your own field names.

### Custom checkers

```php
namespace App\Health;

use Illuminate\Http\Client\Response;
use Rta\ApiHealth\CheckOutcome;
use Rta\ApiHealth\MonitorConfig;
use Rta\ApiHealth\ResponseChecker;

class SmsCreditChecker implements ResponseChecker
{
    public function check(Response $response, MonitorConfig $monitor): CheckOutcome
    {
        $credit = (int) (string) simplexml_load_string($response->body());

        return match (true) {
            $credit < 0 => CheckOutcome::down("SMS API error code: {$credit}"),
            $credit === 0 => CheckOutcome::down('SMS credit is empty'),
            $credit <= 10 => CheckOutcome::down("SMS credit is low: {$credit} remaining"),
            default => CheckOutcome::up(),
        };
    }
}
```

## Commands

```bash
php artisan health:check          # check all APIs now (this is what the scheduler runs)
php artisan health:check sms      # check one API
php artisan health:status         # last known status of every API, no HTTP calls
```

## Use it in code (optional)

```php
use Rta\ApiHealth\Facades\Health;

if (Health::isDown('sms')) {
    // e.g. send the OTP by email instead
}

Health::status('sms');   // MonitorStatus: status, since, error
Health::all();           // every configured API
```

These calls read the last row in `api_health_logs`. They make no HTTP calls. An API that has never failed counts as up.

## Testing

```bash
composer install
vendor/bin/phpunit
```

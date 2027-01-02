# Zenmanage Laravel SDK

[![CI](https://github.com/zenmanage/zenmanage-laravel/actions/workflows/ci.yml/badge.svg)](https://github.com/zenmanage/zenmanage-laravel/actions/workflows/ci.yml) [![Version](https://img.shields.io/packagist/v/zenmanage/zenmanage-laravel)](https://packagist.org/packages/zenmanage/zenmanage-laravel) [![License](https://img.shields.io/github/license/zenmanage/zenmanage-laravel)](LICENSE) [![Codacy Badge](https://app.codacy.com/project/badge/Grade/ac1bf5b11c1a41f0ab2acb75d2c49334)](https://app.codacy.com/gh/zenmanage/zenmanage-laravel/dashboard?utm_source=gh&utm_medium=referral&utm_content=&utm_campaign=Badge_grade)

Add feature flags to your Laravel application in minutes. Control feature rollouts, A/B test, and manage configurations without deploying code.

## Why Zenmanage?

- 🚀 **Fast**: Rules cached locally - ~1ms evaluation time
- 🎯 **Targeted**: Roll out features to specific users, organizations, or segments
- 🛡️ **Safe**: Graceful fallbacks and error handling built-in
- 📊 **Insightful**: Automatic usage tracking (optional)
- 🧪 **Testable**: Easy to mock in tests
- 🔧 **Laravel Native**: Service provider, facade, and artisan commands included

## Installation

```bash
composer require zenmanage/zenmanage-laravel
```

**Requirements**: Laravel 11+, PHP 8.2+

## Key Compatibility

- Supported: case-sensitive server keys prefixed with `srv_`
- Not supported in Laravel SDK: client keys (`cli_`) and mobile keys (`mob_`) (initialization fails fast)

The service provider will be auto-discovered. If you need to manually publish the config:

```bash
php artisan vendor:publish --provider="Zenmanage\Laravel\ZenmanageServiceProvider"
```

## Get Started in 60 Seconds

1. Get your server key (`srv_...`) from [zenmanage.com](https://zenmanage.com)
2. Set your token in `.env`:

```env
ZENMANAGE_ENVIRONMENT_TOKEN=srv_your_server_key_here
```

3. Check a feature flag:

```php
use Zenmanage\Laravel\Facades\Zenmanage;

if (Zenmanage::single('new-dashboard')->isEnabled()) {
    return view('dashboard-v2');
}

return view('dashboard');
```

That's it! 🎉

## Configuration

The only required configuration is the Environment Token (server key prefixed with `srv_`). Configuration values are set in `config/zenmanage.php`:

- `environment_token` - Your Zenmanage server key (`srv_...`) (required)
- `cache_ttl` - Cache duration in seconds (default: 3600)
- `cache_backend` - Cache strategy: 'memory' or 'filesystem' (default: 'memory', see [Caching Rules](#caching-rules))
- `cache_directory` - Directory for filesystem cache (optional)
- `enable_usage_reporting` - Enable automatic usage tracking (default: true)
- `api_endpoint` - API endpoint URL (default: https://api.zenmanage.com)
- `webhook.enabled` - Register the built-in webhook route (default: false, see [Webhooks](#webhooks))
- `webhook.path` - Route path for the webhook endpoint (default: `zenmanage/webhook`)
- `webhook.secret` - Signing secret used to verify incoming webhook requests

The SDK client metadata is set automatically and is not configurable via environment:
- `client_agent` is hard-coded to `zenmanage-laravel`
- `sdk_version` is read from this package's Composer version metadata

```env
ZENMANAGE_ENVIRONMENT_TOKEN=srv_sample
ZENMANAGE_CACHE_BACKEND=filesystem
ZENMANAGE_CACHE_TTL=3600
ZENMANAGE_ENABLE_USAGE_REPORTING=true
ZENMANAGE_API_ENDPOINT=https://api.zenmanage.com
ZENMANAGE_WEBHOOK_ENABLED=false
ZENMANAGE_WEBHOOK_PATH=zenmanage/webhook
ZENMANAGE_WEBHOOK_SECRET=whsec_sample
```

## Common Use Cases

### Roll Out a Feature Gradually

```php
use Zenmanage\Flags\Context\Context;
use Zenmanage\Laravel\Facades\Zenmanage;

// Check if user has access to beta features
$context = Context::single('user', $user->id, $user->name);

$betaAccess = Zenmanage::withContext($context)
    ->single('beta-program')
    ->isEnabled();

if ($betaAccess) {
    // User is in beta program
    $features = $this->getBetaFeatures();
}
```

### A/B Testing

```php
$context = Context::fromArray([
    'type' => 'user',
    'identifier' => $user->id,
    'name' => $user->name,
    'attributes' => [
        ['key' => 'country', 'values' => [['value' => $user->country]]],
    ],
]);

$variant = Zenmanage::withContext($context)
    ->single('checkout-flow')
    ->asString();

if ($variant === 'one-page') {
    return view('checkout.onepage');
}

return view('checkout.multipage');
```

### Percentage Rollouts

Gradually roll out features to a percentage of your users. The SDK handles bucketing automatically using a deterministic CRC32B hash — no manual bucket logic needed.

```php
use Zenmanage\Flags\Context\Context;
use Zenmanage\Laravel\Facades\Zenmanage;

// Just provide a context with an identifier — the SDK does the rest
$context = Context::single('user', $user->id);

$flag = Zenmanage::withContext($context)->single('new-checkout-flow');

if ($flag->isEnabled()) {
    // This user is in the rollout percentage
    return view('checkout.new');
}

// This user is outside the rollout
return view('checkout.classic');
```

**How it works:**
- Configure the rollout percentage (0–100%) and a unique salt in the Zenmanage dashboard
- The SDK hashes `salt:contextIdentifier` to deterministically assign each user to a bucket (0–99)
- Users whose bucket is below the percentage get the rollout value; others get the fallback
- The same user always gets the same result (deterministic), and increasing the percentage never removes previously included users
- Rollout rules can further refine targeting within the rollout group (e.g., only US users in the rollout)

> **Note:** A context `identifier` is required for bucketing. Without one, the user always receives the fallback value.

### Feature Toggles by Organization

```php
$context = Context::fromArray([
    'type' => 'organization',
    'identifier' => $user->organization->id,
    'name' => $user->organization->name,
    'attributes' => [
        ['key' => 'plan', 'values' => [['value' => $user->organization->plan]]],
    ],
]);

$advancedReports = Zenmanage::withContext($context)
    ->single('advanced-reports')
    ->isEnabled();

if ($advancedReports) {
    return $this->getAdvancedReports();
}
```

### Configuration Values

```php
// Get configuration values from flags
$apiTimeout = Zenmanage::single('api-timeout', 5000)->asNumber();
$maxUploadSize = Zenmanage::single('max-upload-mb', 10)->asNumber();
$welcomeMessage = Zenmanage::single('welcome-text', 'Welcome!')->asString();

// Structured (JSON) configuration
$themeConfig = Zenmanage::single('theme-config', ['mode' => 'light'])->asJson();
```

### Kill Switch for Problem Features

```php
// Quickly disable a problematic feature via dashboard
if (Zenmanage::single('new-payment-processor', false)->isEnabled()) {
    return $this->processWithNewSystem($payment);
}

return $this->processWithLegacySystem($payment);
```

## Working with Contexts

Contexts let you target flags to specific users, organizations, or any custom attributes. This is how you do gradual rollouts, A/B tests, and targeted features.

### Simple Context (One Attribute)

```php
use Zenmanage\Flags\Context\Context;

// Target by user ID with name
$context = Context::single('user', $user->id, $user->name);

// Target by organization
$context = Context::single('organization', $company->id, $company->name);

// Target by user with just ID
$context = Context::single('user', $user->id);
```

### Rich Context (Multiple Attributes)

```php
$context = Context::fromArray([
    'type' => 'user',
    'identifier' => $user->id,
    'name' => $user->name,
    'attributes' => [
        ['key' => 'organization', 'values' => [['value' => $user->company->slug]]],
        ['key' => 'plan', 'values' => [['value' => $user->subscription->plan]]],
        ['key' => 'role', 'values' => [['value' => $user->role]]],
        ['key' => 'country', 'values' => [['value' => $user->country]]],
    ],
]);

$premiumFeatures = Zenmanage::withContext($context)
    ->single('premium-dashboard')
    ->isEnabled();
```

**What you get:**
- `type`: Context type (user, organization, etc.)
- `identifier`: Unique identifier for targeting
- `name`: Human-readable display name
- `attributes`: Array of additional attributes for advanced targeting (plan, role, country, etc.)

**When to use contexts:**
- Rolling out to specific users (beta testers)
- Organization-based features (enterprise vs. free)
- Regional features (different countries)
- Role-based access (admins, moderators)
- Plan-based features (pro vs. basic)

## Safe Defaults - Never Break Your App

Always provide defaults for critical features. The SDK will use them if:
- Flag doesn't exist yet
- API is unreachable
- Network issues occur

### Inline Defaults (Recommended)

```php
// If 'new-checkout' doesn't exist, returns true
$enabled = Zenmanage::single('new-checkout', true)->isEnabled();

// Configuration value with fallback
$timeout = Zenmanage::single('api-timeout', 5000)->asNumber();
```

### Default Collections (For Multiple Flags)

```php
use Zenmanage\Flags\DefaultsCollection;

$defaults = DefaultsCollection::fromArray([
    'new-ui' => true,
    'max-upload-size' => 10,
    'welcome-message' => 'Welcome to our app!',
    'feature-x' => false,
]);

$flags = Zenmanage::withDefaults($defaults);

// All these will use defaults if flags don't exist
$newUI = $flags->single('new-ui')->isEnabled();
$maxSize = $flags->single('max-upload-size')->asNumber();
$message = $flags->single('welcome-message')->asString();
```

### Priority Order

When retrieving a flag, the SDK checks in this order:

1. **API Value** - If flag exists in Zenmanage
2. **Inline Default** - Value passed to `single('flag', default)`
3. **Collection Default** - From `DefaultsCollection`
4. **Exception** - If none of the above

```php
$defaults = DefaultsCollection::fromArray(['timeout' => 3000]);

// Uses API value if exists, otherwise inline (5000), then collection (3000)
$timeout = Zenmanage::withDefaults($defaults)
    ->single('timeout', 5000)
    ->asNumber();
```

## Retrieving Feature Flags

### Using the Facade (Recommended)

```php
use Zenmanage\Laravel\Facades\Zenmanage;

// Get all flags
$flags = Zenmanage::all();

// Get a single flag
$flag = Zenmanage::single('flag-key');

// With default
$flag = Zenmanage::single('flag-key', false);
```

### Using Dependency Injection

```php
use Zenmanage\Laravel\Contracts\Client;

class DashboardController extends Controller
{
    public function __construct(private Client $zenmanage) {}

    public function index()
    {
        if ($this->zenmanage->single('new-dashboard')->isEnabled()) {
            return view('dashboard-v2');
        }

        return view('dashboard');
    }
}
```

## Getting Flag Values

### All Flags

```php
$results = Zenmanage::all();

foreach ($results as $flag) {
    $key = $flag->getKey();
    $type = $flag->getType();
    
    // Get value based on type
    if ($flag->getType() === 'boolean') {
        $value = $flag->asBool();
    } elseif ($flag->getType() === 'number') {
        $value = $flag->asNumber();
    } elseif ($flag->getType() === 'json') {
        $value = $flag->asJson();
    } else {
        $value = $flag->asString();
    }
}
```

### Single Flag

```php
$flag = Zenmanage::single('flag-key');

// Boolean check
if ($flag->isEnabled()) {
    // Feature is enabled
}

// Get typed values
$boolValue = $flag->asBool();
$stringValue = $flag->asString();
$numberValue = $flag->asNumber();
$jsonValue = $flag->asJson();
```

> [!TIP]
> `asBool()`/`asString()`/`asNumber()`/`asJson()` never throw when called on the "wrong" type — each falls back to a safe zero value instead. See zenmanage-php's README for the full cross-type coercion reference, which this Laravel wrapper inherits unchanged since `DirectClient` passes `Flag` objects through as-is.

## Reporting Feature Flag Usage

When your application uses a feature flag, it can notify Zenmanage of the usage. This helps Zenmanage determine which flags are active and which may have been abandoned. Note that `single()` automatically reports usage, so you typically don't need to call this manually.

With `zenmanage/zenmanage-php` 5.7.0 or later, `all()` reports too, but only for the flags you use: each flag it returns is reported the first time you read its value, with `isEnabled()`, `getValue()` or one of the `as` methods. Calling `all()`, or returning its flags as JSON, reports nothing.

Reporting never slows down or fails a flag check. Reports are queued, and the package sends them for you:

- after the response has gone out, for a web request
- at the end of an Artisan command
- between a queue worker's jobs, so a slow send doesn't count against a job's timeout
- at the end of each Octane request

A long-running command of your own, such as a daemon, sends them itself between pieces of work:

```php
\Zenmanage\Zenmanage::flushUsageReports();
```

This is the PHP SDK's class, not the facade. See [zenmanage-php](https://github.com/zenmanage/zenmanage-php#usage-reporting) for timeouts, retries and the queue limit.

```php
use Zenmanage\Flags\Context\Context;
use Zenmanage\Laravel\Facades\Zenmanage;

// Report usage (optional - single() does this automatically)
Zenmanage::reportUsage('flag-key');

// Report with context
$context = Context::single('user', 'user-123');
Zenmanage::reportUsage('flag-key', $context);

// Report with the default your code falls back to
Zenmanage::reportUsage('flag-key', $context, false);
```

## Caching Rules

The first flag check loads the rules from the API, and the first one after `cache_ttl` loads them again. Where they are kept in between is up to `cache_backend`:

| | `memory` (default) | `filesystem` |
| --- | --- | --- |
| How long the rules last under PHP-FPM | One request. Each request that checks a flag asks the API | `cache_ttl`, shared by all requests |
| When a change reaches your app | With the next request | Within `cache_ttl`, or at once with the [webhook](#webhooks) |
| When the API can't be reached | Every request asks the API, waits for it and serves your defaults | Flags keep the values they had. After a failed load, no request asks the API for 30 seconds |

**Use `filesystem` in production**, so an outage doesn't change your flags or slow every request down:

```env
ZENMANAGE_CACHE_BACKEND=filesystem
```

The 30 seconds are `cache_ttl` if that is shorter. `refreshRules()` and the webhook don't wait. If there are no rules yet, you get your defaults.

### Queue Workers and Octane

A process that keeps running has the rules in memory with either backend, and loads them again after `cache_ttl`. A webhook or `refreshRules()` call refreshes one worker, the one that runs it, and the cache. The other workers follow when their own `cache_ttl` is over, or when you restart them.

With a `cache_ttl` of 0, a worker keeps its rules until one of those calls reaches it or you restart it, and every PHP-FPM request that checks a flag asks the API.

### What Your Log Shows

Warnings and errors about the rules go to your app's log, through its default channel. When all is well, the package logs nothing. A load that fails because the API can't be reached leaves four entries:

```
WARNING: Failed to fetch rules, retrying
WARNING: Failed to fetch rules, retrying
ERROR: Failed to fetch rules
WARNING: Failed to load rules, keeping the old rules: Failed to fetch rules from API after 3 attempts: ...
```

The last one says why, and if the old rules or your defaults are served. How often you get them in an outage depends on `cache_backend`:

- `filesystem`: about every 30 seconds, from each request that was loading the rules at that moment
- `memory`: from every PHP-FPM request that checks a flag, and about every 30 seconds from each queue or Octane worker

A failed usage report is not logged.

## Refreshing Rules

You can manually refresh the flag rules from the API:

```php
use Zenmanage\Laravel\Facades\Zenmanage;

Zenmanage::refreshRules();
```

This throws a `Zenmanage\Exception\ZenmanageException` if the API can't be reached, and your flags keep the values they had. It also throws if the new rules can't be saved in the cache, because other requests then don't get them.

## Webhooks

Instead of waiting for `cache_ttl` to lapse, the package can register a webhook endpoint that a Zenmanage environment webhook calls to immediately refresh cached flag rules. This is **disabled by default** — you opt in with a config flag:

```env
ZENMANAGE_WEBHOOK_ENABLED=true
ZENMANAGE_WEBHOOK_SECRET=whsec_your_signing_secret
```

When `webhook.enabled` is true, the package registers `POST /zenmanage/webhook` (customize the path with `webhook.path` / `ZENMANAGE_WEBHOOK_PATH`). Requests are rejected with a 401 unless they carry a valid `X-Zenmanage-Signature` header, verified against `webhook.secret` — so `webhook.secret` must be set for the endpoint to accept any requests.

To wire it up:

1. Publish the config if you haven't already: `php artisan vendor:publish --tag=config`.
2. Set `ZENMANAGE_WEBHOOK_ENABLED=true` and `ZENMANAGE_WEBHOOK_SECRET` in your `.env`.
3. In your Zenmanage dashboard, create an environment webhook pointing at `https://your-app.com/zenmanage/webhook`, and copy its signing secret (prefixed `whsec_`) into `ZENMANAGE_WEBHOOK_SECRET`.

On every verified request, the endpoint calls the same `refreshRules()` used above, so your app picks up flag changes immediately instead of on the next cache expiry. If that fails, it answers with a 503 and Zenmanage delivers the webhook again.

Under PHP-FPM, set `cache_backend` to `filesystem`. With `memory` there is nothing to refresh, because each request loads the rules anyway. The files are on one server, so if your app runs on several, the others follow at their own `cache_ttl`. The same goes for [queue workers and Octane](#queue-workers-and-octane).

> **Note:** The webhook route is registered on its own, outside `routes/web.php`, so it isn't part of Laravel's `web` middleware group (and its CSRF protection) by default. If your application applies CSRF verification globally, exclude the webhook path explicitly:
>
> ```php
> // Laravel 11+ (bootstrap/app.php)
> ->withMiddleware(function (Middleware $middleware) {
>     $middleware->validateCsrfTokens(except: [
>         'zenmanage/webhook',
>     ]);
> })
> ```
>
> ```php
> // Laravel 10 and below (App\Http\Middleware\VerifyCsrfToken)
> protected $except = [
>     'zenmanage/webhook',
> ];
> ```

## Testing

Mock the Zenmanage facade in your tests:

```php
use Zenmanage\Flags\Flag;
use Zenmanage\Laravel\Facades\Zenmanage;

public function test_new_feature_for_beta_users()
{
    Zenmanage::shouldReceive('single')
        ->with('beta-feature')
        ->andReturn(new Flag(...));

    // Your test code
}
```

## Contributing

Bug reports and pull requests are welcome on GitHub at https://github.com/zenmanage/zenmanage-laravel. This project is intended to be a safe, welcoming space for collaboration, and contributors are expected to adhere to the [Contributor Covenant](http://contributor-covenant.org) code of conduct.

## License

The library is available as open source under the terms of the [MIT License](http://opensource.org/licenses/MIT).

## Code of Conduct

Everyone interacting in the Zenmanage's code bases, issue trackers, chat rooms and mailing lists is expected to follow the [code of conduct](https://github.com/zenmanage/zenmanage-laravel/blob/master/CODE_OF_CONDUCT.md).

## What is Zenmanage?

[Zenmanage](https://zenmanage.com/) allows you to control which features and settings are enabled in your application giving you better flexibility to deploy code and release features.

Zenmanage was started in 2024 as an alternative to highly complex feature flag tools. Learn more [about us](https://zenmanage.com/).

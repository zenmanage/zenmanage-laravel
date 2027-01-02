# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed
- **With `zenmanage/zenmanage-php` 5.7.0 or later, a flag from `Zenmanage::all()` reports usage the first time its value is read.** Before, flags read through `all()` were never reported. Returning the flags of `all()` as JSON reports nothing. Code that reads the value of every flag marks every flag as used. The reports go out with the others, after the response or between a worker's jobs. ([ZEN-2346](https://linear.app/zenmanage/issue/ZEN-2346))

### Fixed
- `Zenmanage::reportUsage()` takes your default value as a third argument and sends it with the report, as the PHP SDK does. Before, the package had no way to pass it. The `Client` contract keeps its two arguments, so your own implementations of it still work. ([ZEN-2346](https://linear.app/zenmanage/issue/ZEN-2346))

## [6.3.0] - 2026-12-28

The behavior of loading and caching below comes with `zenmanage/zenmanage-php` 5.6.0, which is now the minimum.

### Added
- Warnings and errors about the rules now go to your app's log, through its default channel. Before, an app served its defaults in an outage and nothing said so. A load that fails leaves up to four entries, one of them an error, and the last says why it failed and if the old rules or your defaults are served. If you get alerts from your log, expect one in an outage. Everything else the SDK logs, such as a usage report that failed, stays out, so an app whose rules load gets no new entries. The README has a "What Your Log Shows" section. ([ZEN-2333](https://linear.app/zenmanage/issue/ZEN-2333))

### Changed
- Queue workers and Octane apps load the rules again after `cache_ttl`, which is an hour unless you set it. Before, they kept the rules they started with until you called `refreshRules()`, the webhook reached that worker, or it restarted. With a `cache_ttl` of 0 they still do. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- Clients share the rules. A refresh now also reaches a client you got from `withContext()` or `withDefaults()` before it, so a job that holds on to one can see a flag change. If it needs the same value from start to end, read the flag once and keep the value. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- The PHP SDK caches the rules under a new key, `zenmanage_rules_v3`, and notes a failed load under `zenmanage_rules_wait`. The first request after you upgrade downloads the rules once, because rules cached by an older release are not read. If you set `cache_backend` to `filesystem`, the old file stays in `cache_directory` until you delete it. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- `single()` for a flag without a default throws as before when there are no rules, and its message now says why they failed to load. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))

### Fixed
- An outage of the API no longer makes every flag check ask it again, up to three times, and wait for it. After a failed load, no flag check asks for 30 seconds, or for `cache_ttl` if that is shorter. The webhook and `refreshRules()` still ask at once. Between requests this needs `cache_backend` set to `filesystem`. With the default, `memory`, every PHP-FPM request in an outage still asks the API once, waits for it and serves your defaults. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- With the `filesystem` cache, flags keep their values in an outage that is longer than `cache_ttl`. Before, they went to your defaults. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- A request that was still loading the rules when the webhook refreshed them no longer puts the old ones back in the cache, where they stayed for up to `cache_ttl`. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- A request that reads the `filesystem` cache while another one writes it no longer gets half a file. ([ZEN-1760](https://linear.app/zenmanage/issue/ZEN-1760))
- The README named a setting that does nothing, `ZENMANAGE_USAGE_REPORTING`. To turn usage reports off, set `ZENMANAGE_ENABLE_USAGE_REPORTING=false`. They are on by default, which the README had wrong too. It also no longer mentions `Zenmanage::fake()`, which never existed. ([ZEN-2788](https://linear.app/zenmanage/issue/ZEN-2788))

## [6.2.0] - 2026-12-20

### Added
- Flags are matched correctly when the rules file lists the identifiers of its context and segment rules as digests. The file says so with an `identifier_hash` marker, and the Zenmanage API will send it to versions that can match it. This package takes the matching from `zenmanage/zenmanage-php` 5.5.0, which is now the minimum: it hashes the identifier of your context the same way and compares digests. Rules files without the marker work as before, and percentage rollouts still bucket on the raw identifier. Nothing in your code changes, and the webhook route and the cache settings work as before. ([ZEN-2257](https://linear.app/zenmanage/issue/ZEN-2257))

### Changed
- `zenmanage/zenmanage-php` 5.5.0 caches the rules under a new key, `zenmanage_rules_v2`. The first request after you upgrade downloads the rules once, because rules cached by an older release are not read. If you set `cache_backend` to `filesystem`, the old `zenmanage_rules` file stays in `cache_directory` until you delete it. ([ZEN-2257](https://linear.app/zenmanage/issue/ZEN-2257))

### Fixed
- A flag whose value the SDK can't read is now treated as missing: reading the flag serves your default, and the flag is left out of the list of all flags, for the context that is served such a value. This comes with `zenmanage-php` 5.5.0, which is now the minimum. ([ZEN-2726](https://linear.app/zenmanage/issue/ZEN-2726))

## [6.1.1] - 2026-12-14

### Fixed
- A targeting rule with a comparer the SDK doesn't know no longer makes `single()` and `all()` throw. The rule never matches, negated or not, and later rules still apply. Updated `zenmanage/zenmanage-php` dependency to `^5.4.2`, which carries this and the two fixes below. ([ZEN-2588](https://linear.app/zenmanage/issue/ZEN-2588))
- A flag with no `type`, or with no value to serve (no `target`, or a `target` of `[]`), is now treated as missing: `single()` serves your default and `all()` leaves it out. Before, it was served as an empty string, or taken to be a boolean. A running rollout on such a flag still serves the contexts in it. ([ZEN-2589](https://linear.app/zenmanage/issue/ZEN-2589))
- A rollout percentage outside 0 to 100 no longer makes `single()` and `all()` throw. Below 0 includes nobody, and above 100 includes everyone with an identifier. ([ZEN-2590](https://linear.app/zenmanage/issue/ZEN-2590))

## [6.1.0] - 2026-12-12

### Fixed
- A slow or failing usage report no longer delays `single()`, which could wait more than 30 seconds for it. Updated `zenmanage/zenmanage-php` dependency to `^5.4.0`, which queues usage reports and sends them later. This package sends the queue after the response has gone out, at the end of each Artisan command and Octane request, and between a queue worker's jobs, so a slow send doesn't count against a job's timeout. ([ZEN-2546](https://linear.app/zenmanage/issue/ZEN-2546))

## [6.0.0] - 2026-12-09

### Removed
- Support for PHP 8.1 and Laravel 10. The package now requires PHP 8.2 or later, and `illuminate/support` and `illuminate/http` 11 or later. Laravel 10 needs `nesbot/carbon` 2.x, which has security advisories and no fixed release. Apps on PHP 8.1 or Laravel 10 stay on 5.3.3, and need to upgrade PHP and Laravel before they can take this release. ([ZEN-2580](https://linear.app/zenmanage/issue/ZEN-2580))

### Security
- Updated `zenmanage/zenmanage-php` dependency to `^5.3.0`, which stops sending your API key when the rules file is downloaded from the CDN. Only requests to the API carry it. ([ZEN-2540](https://linear.app/zenmanage/issue/ZEN-2540))

### Fixed
- Updated `zenmanage/zenmanage-php` dependency to `^5.3.0`, which keeps the path on a custom API endpoint. With the endpoint set to `http://host/prefix`, rules and usage requests now go to `http://host/prefix/v1/...` instead of `http://host/v1/...`. If your endpoint has a path the SDK was ignoring, remove it or make sure that path serves the API before upgrading. ([ZEN-2537](https://linear.app/zenmanage/issue/ZEN-2537))
- The webhook route now answers `503` with a JSON `message` when it can't reload the rules, instead of Laravel's exception page with a `500`. The old rules are still served, and Zenmanage retries the delivery as before. The failure is no longer reported as an unhandled exception in your app. ([ZEN-2553](https://linear.app/zenmanage/issue/ZEN-2553))

## [5.3.3] - 2026-12-04

### Fixed
Some contexts will receive different values after upgrading, because negated targeting rules are now the exact opposite of their positive form. Check your `notequal`, `notin`, `notcontains`, `notstartswith`, `notendswith` and `notregex` rules first.

- Updated `zenmanage/zenmanage-php` dependency to `^5.2.3`, which changes how negated rules are evaluated: an attribute `notin` rule no longer matches when any value of the attribute is listed, negated attribute rules now match a context that doesn't have the attribute, and a context `notin` or `notequal` rule now matches when no target applies to the context's type. Since `DirectClient` delegates directly to `FlagManager`, this carries the changes through to Laravel. See zenmanage-php's changelog for each change. ([ZEN-2318](https://linear.app/zenmanage/issue/ZEN-2318))

## [5.3.2] - 2026-11-29

### Fixed
Some contexts will receive different values after upgrading, because these targeting rules were evaluated wrongly. Check your `in`, `notin`, `notequal`, `isnull` and `notnull` rules first.

- Updated `zenmanage/zenmanage-php` dependency to `^5.2.2`, which fixes how context, segment and attribute targeting rules are evaluated: `in`, `notin` and multi-value `notequal` context and segment rules, negated rules on empty segments, exact identifier comparison in segment rules, and attribute `isnull`/`notnull`. Since `DirectClient` delegates directly to `FlagManager`, this carries the fixes through to Laravel. See zenmanage-php's changelog for each change. ([ZEN-2292](https://linear.app/zenmanage/issue/ZEN-2292))

## [5.3.0] - 2026-09-23

### Added
- Requires `zenmanage/zenmanage-php` ^5.2.0, which adds the `json` flag type. `Flag::asJson()` (and array/object defaults typed as `json` instead of stringified) now work through this Laravel wrapper — `DirectClient` and the `Zenmanage` facade already pass through `Flag` objects untouched, so no wrapper-specific code was needed. See zenmanage-php's README for the full cross-type coercion reference. ([ZEN-1383](https://linear.app/zenmanage/issue/ZEN-1383))

## [5.2.1] - 2026-09-23

### Fixed
- Updated `zenmanage/zenmanage-php` dependency to `^5.1.4`, which makes flag `type` parsing tolerant of an unrecognized flag type (e.g. a future `json` type) — degrading it to the caller's default instead of a thrown exception or a mis-parsed value. Since `DirectClient` delegates directly to `FlagManager`, this carries the same fix through to Laravel. ([ZEN-1667](https://linear.app/zenmanage/issue/ZEN-1667))

## [5.2.0] - 2026-08-16

### Added
- Built-in webhook endpoint (`POST /zenmanage/webhook` by default) that a Zenmanage environment webhook can call to immediately refresh cached flag rules instead of waiting for `cache_ttl` to lapse. Disabled by default — enable it with `webhook.enabled` (`ZENMANAGE_WEBHOOK_ENABLED`) and configure `webhook.secret` (`ZENMANAGE_WEBHOOK_SECRET`) to verify the `X-Zenmanage-Signature` header on incoming requests. See the README's Webhooks section. ([ZEN-1072](https://linear.app/zenmanage/issue/ZEN-1072))

## [5.1.3] - 2026-08-16

### Fixed
- Updated `zenmanage/zenmanage-php` dependency to `^5.1.3`, which fixes `FlagManager::all()` to fall back to the configured `DefaultsCollection` on a per-key basis — previously a `DefaultsCollection` set via `withDefaults()` was silently ignored by `all()`, so a total rule-loading failure returned an empty array instead of the configured defaults. Since `DirectClient::all()` delegates directly to `FlagManager::all()`, this fixes the same gap for Laravel. ([ZEN-1100](https://linear.app/zenmanage/issue/ZEN-1100))

## [5.1.2] - 2026-08-05

### Fixed
- Updated `zenmanage/zenmanage-php` dependency to `^5.1.2`, which fixes `FlagManager::single()` to report the effective default value (inline parameter, falling back to a `DefaultsCollection` entry) on every usage report, including when the flag is found and evaluated normally — previously the default was only sent on the fallback paths. Since `DirectClient::single()` delegates directly to `FlagManager::single()`, this fixes the same gap for Laravel. ([ZEN-1120](https://linear.app/zenmanage/issue/ZEN-1120))

## [5.1.1] - 2026-08-05

### Changed
- Updated `zenmanage/zenmanage-php` dependency to `^5.1.1`, which renames SDK request headers to use a consistent `X-ZEN-` prefix, matching the server-side convention:
  - `X-API-Key` → `X-ZEN-API-KEY`
  - `X-ZENMANAGE-CONTEXT` → `X-ZEN-CONTEXT`
  - `X-Default-Value` → `X-ZEN-DEFAULT-VALUE`
  - The API still accepts the old header names as legacy aliases, so this is non-breaking.

## [5.0.0] - 2026-05-29

### Changed
- Minimum PHP version raised to **8.1** — PHP 8.0 is no longer supported
- Updated `zenmanage/zenmanage-php` dependency to `^5.0.0`

### Removed
- PHP 8.0 support

[English](README.md) | [Türkçe](README.tr.md)

# cachefresh

[![CI](https://github.com/yilmazmurad/cachefresh/actions/workflows/ci.yml/badge.svg)](https://github.com/yilmazmurad/cachefresh/actions/workflows/ci.yml)
![PHP](https://img.shields.io/badge/php-8.3%20%7C%208.4-777bb4)
![License](https://img.shields.io/badge/license-MIT-green)

**Zero-dependency RFC 9111 HTTP caching toolkit for PHP 8.3+.** Parse and build `Cache-Control`,
compute the *current age* and *freshness lifetime* of a response exactly as the RFC defines them,
decide whether a response may be stored, and decide what to do with a stored response when a new
request arrives: serve it fresh, serve it stale while revalidating (RFC 5861), serve it on error,
or revalidate first.

It is not a cache. It is the **rules engine** you put in front of any storage (PSR-6/PSR-16,
Redis, APCu, files, a database…) when you write an HTTP client cache, a reverse proxy, an API
gateway or a CDN-aware middleware. It works with plain arrays or PSR-7 `getHeaders()` output and
takes the clock as a parameter, so every decision is deterministic and unit-testable.

## Features

- `CacheControl` — lenient parser / strict serialiser for RFC 9111 §5.2:
  quoted-strings with commas and escapes, case-insensitive names, first-occurrence-wins,
  delta-seconds validation and clamping to 2^31, qualified `private="…"` / `no-cache="…"`
  field lists, unknown extensions preserved, immutable fluent builder (`withMaxAge()`,
  `withStaleWhileRevalidate()`, …).
- All standard directives: `max-age`, `s-maxage`, `no-store`, `no-cache`, `private`, `public`,
  `must-revalidate`, `proxy-revalidate`, `must-understand`, `no-transform`, `only-if-cached`,
  `max-stale`, `min-fresh`, `immutable` (RFC 8246), `stale-while-revalidate`, `stale-if-error` (RFC 5861).
- `HttpDate` — RFC 9110 §5.6.7 parser for IMF-fixdate, RFC 850 (two-digit year rule) and asctime,
  plus formatter.
- `CacheEntry` — **age calculation of RFC 9111 §4.2.3** (`apparent_age`, `response_delay`,
  `corrected_initial_age`, `resident_time`, `current_age`) with safe handling of missing/invalid
  `Date` and `Age`, clock skew and clocks going backwards.
- `CachePolicy` (private or shared cache):
  - freshness lifetime: `s-maxage` (shared only) → `max-age` → `Expires − Date` (invalid `Expires`
    such as `0` = already expired) → **heuristic** 10 % of `Date − Last-Modified` with a
    configurable fraction and cap, only for heuristically cacheable statuses or `public`;
  - **storability** (§3): method, status, `no-store` (request and response), `must-understand`,
    `private` in shared caches, `Authorization` rule (§3.5), `Vary: *`;
  - **evaluation** returning a `Decision` enum — `Fresh`, `StaleAllowed`, `StaleWhileRevalidate`,
    `Revalidate` — honouring request `no-cache`, `Pragma: no-cache`, `max-age`, `min-fresh`,
    `max-stale`, `stale-if-error` and the directives that forbid serving stale content
    (`must-revalidate`, `proxy-revalidate`, `s-maxage`, `no-cache`);
  - `Evaluation` with `ttl()`, `staleness()`, `canServeOnError()`, `ageHeader()` and
    `retainFor` (how long the entry is still useful — perfect as a storage TTL).
- No dependencies, no global state, `declare(strict_types=1)`, readonly classes & enums,
  PHPStan level max, 79 PHPUnit tests.

## Installation

The package is not published on Packagist; install it straight from GitHub with a VCS repository:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/yilmazmurad/cachefresh" }
    ]
}
```

```bash
composer require yilmazmurad/cachefresh:^1.0
```

Or in one go:

```bash
composer config repositories.cachefresh vcs https://github.com/yilmazmurad/cachefresh
composer require yilmazmurad/cachefresh:^1.0
```

Requires PHP 8.3 or newer.

## Usage

### Parse and build Cache-Control

```php
use Yilmazmurad\CacheFresh\CacheControl;

$cc = CacheControl::parse('public, max-age=3600, stale-while-revalidate=60, private="set-cookie"');
$cc->maxAge();                // 3600
$cc->staleWhileRevalidate();  // 60
$cc->privateFields();         // ['set-cookie']
$cc->noStore();               // false

$header = CacheControl::empty()
    ->withPublic()
    ->withMaxAge(60)
    ->withSMaxAge(600)
    ->withStaleIfError(86400)
    ->toString();             // "public, max-age=60, s-maxage=600, stale-if-error=86400"

CacheControl::fromArray(['no-cache' => ['set-cookie'], 'max-age' => 0])->toString();
// 'no-cache="set-cookie", max-age=0'
```

### Should I store this response?

```php
use Yilmazmurad\CacheFresh\CachePolicy;

$policy = CachePolicy::sharedCache();   // or CachePolicy::privateCache()

$policy->isStorable('GET', 200, $response->getHeaders(), $request->getHeaders());
```

### Age, freshness and what to do on the next request

```php
use Yilmazmurad\CacheFresh\CacheEntry;
use Yilmazmurad\CacheFresh\Decision;

// Timestamps from YOUR clock: when the request was sent and when the response arrived.
$entry = new CacheEntry($status, $responseHeaders, $requestSentAt, $responseReceivedAt);

$evaluation = $policy->evaluate($entry, time(), $incomingRequestHeaders);

match ($evaluation->decision) {
    Decision::Fresh, Decision::StaleAllowed => $serve($entry, age: $evaluation->ageHeader()),
    Decision::StaleWhileRevalidate         => [$serve($entry), $refreshInBackground()],
    Decision::Revalidate                   => $sendConditionalRequest($entry), // If-None-Match / If-Modified-Since
};

// When the origin is down (5xx / network error):
if ($evaluation->canServeOnError()) {
    $serve($entry);
}

// Use as a storage TTL (e.g. PSR-16 $cache->set($key, $entry, $evaluation->retainFor)):
$evaluation->retainFor;
$evaluation->lifetime->seconds;  // e.g. 3600
$evaluation->lifetime->source;   // LifetimeSource::MaxAge / SMaxAge / Expires / Heuristic / None
$evaluation->ttl();              // seconds of freshness left (negative when stale)
```

### Heuristic freshness

```php
$policy = new CachePolicy(
    shared: false,
    heuristicFraction: 0.1,       // RFC 9111 §4.2.2 suggestion
    heuristicMaxLifetime: 86400,  // cap (seconds)
    allowHeuristic: true,
);
```

### HTTP dates

```php
use Yilmazmurad\CacheFresh\HttpDate;

HttpDate::parse('Sun, 06 Nov 1994 08:49:37 GMT');   // 784111777
HttpDate::parse('Sunday, 06-Nov-94 08:49:37 GMT');  // 784111777
HttpDate::parse('Sun Nov  6 08:49:37 1994');        // 784111777
HttpDate::format(784111777);                        // "Sun, 06 Nov 1994 08:49:37 GMT"
```

A runnable demo lives in [`examples/demo.php`](examples/demo.php).

## Design notes

- When a directive is repeated, the first occurrence is used (RFC 9111 §4.2.1).
- Qualified `no-cache="field"` does not force revalidation; it is exposed via `noCacheFields()`
  so you can strip those fields. Any form of `private` makes a response non-storable for shared caches.
- `Pragma: no-cache` is honoured only when the request has no `Cache-Control` (§5.4).
- `206` and `304` are not treated as storable: they need merge logic that belongs to your cache.

## Development

```bash
composer install
composer test      # PHPUnit
composer analyse   # PHPStan, level max
composer lint      # php-cs-fixer (dry run); `composer fix` to apply
composer ci        # all of the above
```

CI runs on GitHub Actions for PHP 8.3 and 8.4.

## License

[MIT](LICENSE) © Murat Yılmaz

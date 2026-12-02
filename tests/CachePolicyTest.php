<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yilmazmurad\CacheFresh\CacheEntry;
use Yilmazmurad\CacheFresh\CachePolicy;
use Yilmazmurad\CacheFresh\Decision;
use Yilmazmurad\CacheFresh\HttpDate;
use Yilmazmurad\CacheFresh\LifetimeSource;

final class CachePolicyTest extends TestCase
{
    private const int T = 1764694800;

    /**
     * @param array<string, string|list<string>> $headers
     */
    private static function entry(array $headers, int $status = 200): CacheEntry
    {
        return CacheEntry::receivedAt($status, ['Date' => HttpDate::format(self::T)] + $headers, self::T);
    }

    // ---- freshness lifetime -------------------------------------------------

    public function test_shared_cache_prefers_s_maxage(): void
    {
        $entry = self::entry(['Cache-Control' => 'max-age=60, s-maxage=600']);

        $shared = CachePolicy::sharedCache()->freshnessLifetime($entry);
        self::assertSame(600, $shared->seconds);
        self::assertSame(LifetimeSource::SMaxAge, $shared->source);
        self::assertTrue($shared->isExplicit());

        $private = CachePolicy::privateCache()->freshnessLifetime($entry);
        self::assertSame(60, $private->seconds);
        self::assertSame(LifetimeSource::MaxAge, $private->source);
    }

    public function test_expires_relative_to_date(): void
    {
        $entry = self::entry(['Expires' => HttpDate::format(self::T + 120)]);
        $lifetime = CachePolicy::privateCache()->freshnessLifetime($entry);

        self::assertSame(120, $lifetime->seconds);
        self::assertSame(LifetimeSource::Expires, $lifetime->source);
    }

    public function test_max_age_overrides_expires(): void
    {
        $entry = self::entry(['Expires' => HttpDate::format(self::T + 120), 'Cache-Control' => 'max-age=5']);
        self::assertSame(5, CachePolicy::privateCache()->freshnessLifetime($entry)->seconds);
    }

    public function test_invalid_expires_means_already_expired(): void
    {
        $entry = self::entry(['Expires' => '0']);
        $lifetime = CachePolicy::privateCache()->freshnessLifetime($entry);

        self::assertSame(0, $lifetime->seconds);
        self::assertSame(LifetimeSource::Expires, $lifetime->source);
        self::assertSame(0, CachePolicy::privateCache()->freshnessLifetime(self::entry(['Expires' => HttpDate::format(self::T - 60)]))->seconds);
    }

    public function test_heuristic_lifetime_is_ten_percent_of_last_modified_age(): void
    {
        $entry = self::entry(['Last-Modified' => HttpDate::format(self::T - 10_000)]);
        $lifetime = CachePolicy::privateCache()->freshnessLifetime($entry);

        self::assertSame(1000, $lifetime->seconds);
        self::assertSame(LifetimeSource::Heuristic, $lifetime->source);
        self::assertFalse($lifetime->isExplicit());
    }

    public function test_heuristic_lifetime_is_capped_and_configurable(): void
    {
        $entry = self::entry(['Last-Modified' => HttpDate::format(self::T - 365 * 86400)]);

        self::assertSame(86400, CachePolicy::privateCache()->freshnessLifetime($entry)->seconds);
        self::assertSame(3600, (new CachePolicy(heuristicFraction: 0.5, heuristicMaxLifetime: 3600))->freshnessLifetime($entry)->seconds);
        self::assertSame(LifetimeSource::None, (new CachePolicy(allowHeuristic: false))->freshnessLifetime($entry)->source);
    }

    public function test_no_heuristic_for_non_cacheable_status_unless_public(): void
    {
        $headers = ['Last-Modified' => HttpDate::format(self::T - 10_000)];

        self::assertSame(LifetimeSource::None, CachePolicy::privateCache()->freshnessLifetime(self::entry($headers, 302))->source);
        self::assertSame(1000, CachePolicy::privateCache()->freshnessLifetime(self::entry($headers + ['Cache-Control' => 'public'], 302))->seconds);
    }

    public function test_no_heuristic_without_usable_last_modified(): void
    {
        $policy = CachePolicy::privateCache();
        self::assertSame(LifetimeSource::None, $policy->freshnessLifetime(self::entry([]))->source);
        self::assertSame(LifetimeSource::None, $policy->freshnessLifetime(self::entry(['Last-Modified' => 'garbage']))->source);
        self::assertSame(LifetimeSource::None, $policy->freshnessLifetime(self::entry(['Last-Modified' => HttpDate::format(self::T + 5)]))->source);
    }

    // ---- evaluation ---------------------------------------------------------

    public function test_fresh_then_stale(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=60']);

        $fresh = $policy->evaluate($entry, self::T + 10);
        self::assertSame(Decision::Fresh, $fresh->decision);
        self::assertTrue($fresh->isFresh());
        self::assertSame(50, $fresh->ttl());
        self::assertSame(0, $fresh->staleness());
        self::assertSame('10', $fresh->ageHeader());
        self::assertSame(50, $fresh->retainFor);

        $stale = $policy->evaluate($entry, self::T + 70);
        self::assertSame(Decision::Revalidate, $stale->decision);
        self::assertFalse($stale->isFresh());
        self::assertSame(10, $stale->staleness());
        self::assertFalse($stale->canServeOnError());
        self::assertSame(0, $stale->retainFor);
    }

    public function test_exactly_at_lifetime_is_stale(): void
    {
        $evaluation = CachePolicy::privateCache()->evaluate(self::entry(['Cache-Control' => 'max-age=60']), self::T + 60);
        self::assertSame(Decision::Revalidate, $evaluation->decision);
    }

    public function test_stale_while_revalidate_window(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=60, stale-while-revalidate=30']);

        $fresh = $policy->evaluate($entry, self::T + 30);
        self::assertSame(Decision::Fresh, $fresh->decision);
        self::assertSame(60, $fresh->staleWhileRevalidateRemaining);
        self::assertSame(60, $fresh->retainFor);

        $swr = $policy->evaluate($entry, self::T + 75);
        self::assertSame(Decision::StaleWhileRevalidate, $swr->decision);
        self::assertTrue($swr->decision->canServeImmediately());
        self::assertTrue($swr->decision->needsRevalidation());
        self::assertSame(15, $swr->staleWhileRevalidateRemaining);

        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 90)->decision);
    }

    public function test_stale_if_error_from_response_and_request(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=60, stale-if-error=300']);

        $evaluation = $policy->evaluate($entry, self::T + 200);
        self::assertSame(Decision::Revalidate, $evaluation->decision);
        self::assertTrue($evaluation->canServeOnError());
        self::assertSame(160, $evaluation->staleIfErrorRemaining);
        self::assertSame(160, $evaluation->retainFor);

        self::assertFalse($policy->evaluate($entry, self::T + 400)->canServeOnError());

        $plain = self::entry(['Cache-Control' => 'max-age=60']);
        self::assertTrue($policy->evaluate($plain, self::T + 100, ['Cache-Control' => 'stale-if-error=60'])->canServeOnError());
    }

    #[DataProvider('staleForbidding')]
    public function test_directives_that_forbid_serving_stale(string $cacheControl, bool $shared): void
    {
        $policy = new CachePolicy(shared: $shared);
        $entry = self::entry(['Cache-Control' => $cacheControl.', stale-while-revalidate=600, stale-if-error=600']);
        $evaluation = $policy->evaluate($entry, self::T + 120, ['Cache-Control' => 'max-stale']);

        self::assertSame(Decision::Revalidate, $evaluation->decision);
        self::assertFalse($evaluation->canServeOnError());
        self::assertSame(0, $evaluation->staleWhileRevalidateRemaining);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function staleForbidding(): iterable
    {
        yield 'must-revalidate' => ['max-age=60, must-revalidate', false];
        yield 'proxy-revalidate on shared' => ['max-age=60, proxy-revalidate', true];
        yield 's-maxage on shared' => ['s-maxage=60', true];
    }

    public function test_proxy_revalidate_does_not_affect_private_cache(): void
    {
        $entry = self::entry(['Cache-Control' => 'max-age=60, proxy-revalidate, stale-while-revalidate=600']);
        self::assertSame(Decision::StaleWhileRevalidate, CachePolicy::privateCache()->evaluate($entry, self::T + 120)->decision);
    }

    public function test_response_no_cache_always_revalidates(): void
    {
        $entry = self::entry(['Cache-Control' => 'no-cache, max-age=600']);
        $evaluation = CachePolicy::privateCache()->evaluate($entry, self::T + 1);

        self::assertSame(Decision::Revalidate, $evaluation->decision);
        self::assertTrue($evaluation->isFresh());
        self::assertFalse($evaluation->decision->canServeImmediately());
    }

    public function test_request_no_cache_and_pragma(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=600']);

        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 1, ['Cache-Control' => 'no-cache'])->decision);
        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 1, ['Pragma' => 'no-cache'])->decision);
        // Pragma is ignored when Cache-Control is present (RFC 9111 §5.4).
        self::assertSame(Decision::Fresh, $policy->evaluate($entry, self::T + 1, ['Pragma' => 'no-cache', 'Cache-Control' => 'max-stale=0'])->decision);
    }

    public function test_request_max_age_and_min_fresh(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=600']);

        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 100, ['Cache-Control' => 'max-age=50'])->decision);
        self::assertSame(Decision::Fresh, $policy->evaluate($entry, self::T + 100, ['Cache-Control' => 'max-age=100'])->decision);
        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 100, ['Cache-Control' => 'min-fresh=501'])->decision);
        self::assertSame(Decision::Fresh, $policy->evaluate($entry, self::T + 100, ['Cache-Control' => 'min-fresh=500'])->decision);
    }

    public function test_request_max_stale(): void
    {
        $policy = CachePolicy::privateCache();
        $entry = self::entry(['Cache-Control' => 'max-age=60']);

        $allowed = $policy->evaluate($entry, self::T + 90, ['Cache-Control' => 'max-stale=30']);
        self::assertSame(Decision::StaleAllowed, $allowed->decision);
        self::assertFalse($allowed->decision->needsRevalidation());
        self::assertTrue($allowed->canServeOnError());

        self::assertSame(Decision::Revalidate, $policy->evaluate($entry, self::T + 91, ['Cache-Control' => 'max-stale=30'])->decision);
        self::assertSame(Decision::StaleAllowed, $policy->evaluate($entry, self::T + 999_999, ['Cache-Control' => 'max-stale'])->decision);
    }

    public function test_upstream_age_counts_towards_staleness(): void
    {
        $entry = CacheEntry::receivedAt(200, ['Cache-Control' => 'max-age=60', 'Age' => '55'], self::T);
        $evaluation = CachePolicy::privateCache()->evaluate($entry, self::T + 4);

        self::assertSame(59, $evaluation->currentAge);
        self::assertSame(1, $evaluation->ttl());
        self::assertSame(Decision::Revalidate, CachePolicy::privateCache()->evaluate($entry, self::T + 5)->decision);
    }

    public function test_response_without_lifetime_is_stale(): void
    {
        $evaluation = CachePolicy::privateCache()->evaluate(self::entry([]), self::T);
        self::assertSame(LifetimeSource::None, $evaluation->lifetime->source);
        self::assertSame(Decision::Revalidate, $evaluation->decision);
    }

    // ---- storability --------------------------------------------------------

    public function test_storable_basics(): void
    {
        $policy = CachePolicy::sharedCache();

        self::assertTrue($policy->isStorable('GET', 200, []));
        self::assertTrue($policy->isStorable('head', 404, []));
        self::assertFalse($policy->isStorable('POST', 200, ['Cache-Control' => 'max-age=60']));
        self::assertFalse($policy->isStorable('GET', 206, ['Cache-Control' => 'max-age=60']));
        self::assertFalse($policy->isStorable('GET', 304, ['Cache-Control' => 'max-age=60']));
        self::assertFalse($policy->isStorable('GET', 101, []));
        self::assertFalse($policy->isStorable('GET', 302, []), 'not heuristically cacheable and no explicit freshness');
        self::assertTrue($policy->isStorable('GET', 302, ['Cache-Control' => 'max-age=60']));
        self::assertTrue($policy->isStorable('GET', 302, ['Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT']));
        self::assertTrue($policy->isStorable('GET', 307, ['Cache-Control' => 's-maxage=60']));
        self::assertFalse(CachePolicy::privateCache()->isStorable('GET', 307, ['Cache-Control' => 's-maxage=60']));
        self::assertTrue($policy->isStorable('GET', 500, ['Cache-Control' => 'public']));
    }

    public function test_no_store_in_response_or_request(): void
    {
        $policy = CachePolicy::privateCache();

        self::assertFalse($policy->isStorable('GET', 200, ['Cache-Control' => 'no-store, max-age=60']));
        self::assertFalse($policy->isStorable('GET', 200, ['Cache-Control' => 'max-age=60'], ['Cache-Control' => 'no-store']));
    }

    public function test_must_understand_overrides_no_store_for_understood_status(): void
    {
        $policy = CachePolicy::privateCache();

        self::assertTrue($policy->isStorable('GET', 200, ['Cache-Control' => 'must-understand, no-store, max-age=60']));
        self::assertFalse($policy->isStorable('GET', 299, ['Cache-Control' => 'must-understand, no-store, max-age=60']));
        self::assertFalse($policy->isStorable('GET', 299, ['Cache-Control' => 'must-understand, max-age=60']));
    }

    public function test_private_responses(): void
    {
        self::assertFalse(CachePolicy::sharedCache()->isStorable('GET', 200, ['Cache-Control' => 'private, max-age=60']));
        self::assertTrue(CachePolicy::privateCache()->isStorable('GET', 200, ['Cache-Control' => 'private, max-age=60']));
        self::assertTrue(CachePolicy::privateCache()->isStorable('GET', 302, ['Cache-Control' => 'private']));
    }

    public function test_authorization_rules_for_shared_cache(): void
    {
        $shared = CachePolicy::sharedCache();
        $auth = ['Authorization' => 'Bearer x'];

        self::assertFalse($shared->isStorable('GET', 200, ['Cache-Control' => 'max-age=60'], $auth));
        self::assertTrue($shared->isStorable('GET', 200, ['Cache-Control' => 'public, max-age=60'], $auth));
        self::assertTrue($shared->isStorable('GET', 200, ['Cache-Control' => 's-maxage=60'], $auth));
        self::assertTrue($shared->isStorable('GET', 200, ['Cache-Control' => 'max-age=60, must-revalidate'], $auth));
        self::assertTrue(CachePolicy::privateCache()->isStorable('GET', 200, ['Cache-Control' => 'max-age=60'], $auth));
    }

    public function test_vary_star_is_not_storable(): void
    {
        self::assertFalse(CachePolicy::privateCache()->isStorable('GET', 200, ['Cache-Control' => 'max-age=60', 'Vary' => '*']));
        self::assertTrue(CachePolicy::privateCache()->isStorable('GET', 200, ['Cache-Control' => 'max-age=60', 'Vary' => 'Accept']));
    }

    public function test_rejects_invalid_configuration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CachePolicy(heuristicFraction: 1.5);
    }

    public function test_rejects_negative_heuristic_cap(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CachePolicy(heuristicMaxLifetime: -1);
    }
}

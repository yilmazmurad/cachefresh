<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * RFC 9111 rules for a private (browser/SDK) or shared (proxy/CDN/gateway) cache.
 *
 * Stateless and side-effect free: you pass the clock values in, so results are
 * fully deterministic and easy to test.
 */
final readonly class CachePolicy
{
    /** Status codes that are heuristically cacheable (RFC 9110 §15.1). */
    public const array HEURISTICALLY_CACHEABLE = [200, 203, 204, 206, 300, 301, 308, 404, 405, 410, 414, 501];

    /** Status codes this library "understands" for must-understand (RFC 9111 §5.2.2.3). */
    public const array UNDERSTOOD = [200, 203, 204, 300, 301, 302, 303, 307, 308, 404, 405, 410, 414, 501];

    /**
     * @param bool  $shared                   true for a shared cache (honours s-maxage, private, proxy-revalidate, Authorization rules)
     * @param float $heuristicFraction        fraction of (Date - Last-Modified) used as heuristic lifetime (RFC 9111 §4.2.2 suggests 10%)
     * @param int   $heuristicMaxLifetime     upper bound for heuristic lifetimes, in seconds
     * @param bool  $allowHeuristic           set to false to disable heuristic freshness entirely
     */
    public function __construct(
        public bool $shared = false,
        public float $heuristicFraction = 0.1,
        public int $heuristicMaxLifetime = 86400,
        public bool $allowHeuristic = true,
    ) {
        if ($heuristicFraction < 0.0 || $heuristicFraction > 1.0) {
            throw new \InvalidArgumentException('heuristicFraction must be between 0 and 1.');
        }
        if ($heuristicMaxLifetime < 0) {
            throw new \InvalidArgumentException('heuristicMaxLifetime must not be negative.');
        }
    }

    public static function privateCache(): self
    {
        return new self(shared: false);
    }

    public static function sharedCache(): self
    {
        return new self(shared: true);
    }

    /**
     * May this response be stored at all (RFC 9111 §3)?
     *
     * @param Headers|array<string, string|int|list<string|int>> $responseHeaders
     * @param Headers|array<string, string|int|list<string|int>> $requestHeaders
     */
    public function isStorable(string $method, int $status, Headers|array $responseHeaders, Headers|array $requestHeaders = []): bool
    {
        $method = strtoupper($method);
        if ('GET' !== $method && 'HEAD' !== $method) {
            return false;
        }
        // Only final responses; partial content and 304 need special merging logic.
        if ($status < 200 || 206 === $status || 304 === $status) {
            return false;
        }

        $response = Headers::from($responseHeaders);
        $request = Headers::from($requestHeaders);
        $cc = CacheControl::fromHeaders($response);
        $requestCc = CacheControl::fromHeaders($request);

        $understood = \in_array($status, self::UNDERSTOOD, true);
        if ($cc->mustUnderstand() && !$understood) {
            return false;
        }
        if ($cc->noStore() && !($cc->mustUnderstand() && $understood)) {
            return false;
        }
        if ($requestCc->noStore()) {
            return false;
        }
        if ($this->shared && $cc->isPrivate()) {
            return false;
        }
        if ($this->shared && $request->has('authorization')
            && !($cc->mustRevalidate() || $cc->isPublic() || null !== $cc->sMaxAge())) {
            return false;
        }
        if ('*' === trim((string) $response->line('vary'))) {
            return false;
        }

        return $cc->isPublic()
            || ($this->shared && null !== $cc->sMaxAge())
            || (!$this->shared && $cc->isPrivate())
            || null !== $cc->maxAge()
            || $response->has('expires')
            || \in_array($status, self::HEURISTICALLY_CACHEABLE, true);
    }

    /**
     * Freshness lifetime of a response (RFC 9111 §4.2.1, heuristics per §4.2.2).
     */
    public function freshnessLifetime(CacheEntry $entry): Lifetime
    {
        $cc = $entry->cacheControl;

        if ($this->shared && null !== ($sMaxAge = $cc->sMaxAge())) {
            return new Lifetime($sMaxAge, LifetimeSource::SMaxAge);
        }
        if (null !== ($maxAge = $cc->maxAge())) {
            return new Lifetime($maxAge, LifetimeSource::MaxAge);
        }

        $expires = $entry->headers->first('expires');
        if (null !== $expires) {
            // An invalid Expires value (notably "0") means "already expired".
            $expiresAt = HttpDate::parse($expires, $entry->responseTime);
            $seconds = null === $expiresAt ? 0 : max(0, $expiresAt - $entry->dateValue());

            return new Lifetime($seconds, LifetimeSource::Expires);
        }

        $heuristic = $this->heuristicLifetime($entry);

        return null === $heuristic
            ? new Lifetime(0, LifetimeSource::None)
            : new Lifetime($heuristic, LifetimeSource::Heuristic);
    }

    /**
     * Decides how a stored response may be used for a request arriving at $now.
     *
     * @param Headers|array<string, string|int|list<string|int>> $requestHeaders
     */
    public function evaluate(CacheEntry $entry, int $now, Headers|array $requestHeaders = []): Evaluation
    {
        $request = Headers::from($requestHeaders);
        $requestCc = CacheControl::fromHeaders($request);
        $cc = $entry->cacheControl;

        $age = $entry->currentAge($now);
        $lifetime = $this->freshnessLifetime($entry);
        $ttl = $lifetime->seconds - $age;
        $staleness = max(0, -$ttl);

        // Stale responses must never be served when an in-protocol directive forbids it (§4.2.4).
        $staleForbidden = $cc->mustRevalidate()
            || $cc->noCache()
            || ($this->shared && ($cc->proxyRevalidate() || null !== $cc->sMaxAge()));

        $swr = $staleForbidden ? 0 : ($cc->staleWhileRevalidate() ?? 0);
        $sie = $staleForbidden ? 0 : max($cc->staleIfError() ?? 0, $requestCc->staleIfError() ?? 0);
        $swrRemaining = max(0, $ttl + $swr);
        $sieRemaining = max(0, $ttl + $sie);

        $evaluation = static fn (Decision $decision): Evaluation => new Evaluation(
            $decision,
            $age,
            $lifetime,
            $sieRemaining,
            $swr > 0 ? $swrRemaining : 0,
            max(0, $ttl, $swrRemaining, $sieRemaining),
        );

        // Client or server demands revalidation.
        $pragmaNoCache = !$request->has('cache-control')
            && 1 === preg_match('/(^|,)\s*no-cache\s*(,|$)/i', (string) $request->line('pragma'));
        if ($cc->noCache() || $requestCc->noCache() || $pragmaNoCache) {
            return $evaluation(Decision::Revalidate);
        }

        $requestMaxAge = $requestCc->maxAge();
        if (null !== $requestMaxAge && $age > $requestMaxAge) {
            return $evaluation(Decision::Revalidate);
        }

        if ($ttl > 0) {
            $minFresh = $requestCc->minFresh();
            if (null === $minFresh || $ttl >= $minFresh) {
                return $evaluation(Decision::Fresh);
            }

            return $evaluation(Decision::Revalidate);
        }

        if ($staleForbidden) {
            return $evaluation(Decision::Revalidate);
        }

        $maxStale = $requestCc->maxStale();
        if (null !== $maxStale && $staleness <= $maxStale) {
            return $evaluation(Decision::StaleAllowed);
        }

        if ($swr > 0 && $staleness < $swr) {
            return $evaluation(Decision::StaleWhileRevalidate);
        }

        return $evaluation(Decision::Revalidate);
    }

    private function heuristicLifetime(CacheEntry $entry): ?int
    {
        if (!$this->allowHeuristic) {
            return null;
        }
        if (!$entry->cacheControl->isPublic() && !\in_array($entry->status, self::HEURISTICALLY_CACHEABLE, true)) {
            return null;
        }

        $lastModified = $entry->headers->first('last-modified');
        $lastModifiedAt = null === $lastModified ? null : HttpDate::parse($lastModified, $entry->responseTime);
        if (null === $lastModifiedAt) {
            return null;
        }

        $elapsed = $entry->dateValue() - $lastModifiedAt;
        if ($elapsed <= 0) {
            return null;
        }

        return min((int) floor($elapsed * $this->heuristicFraction), $this->heuristicMaxLifetime);
    }
}

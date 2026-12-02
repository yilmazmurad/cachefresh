<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * The result of evaluating a stored response against a request at a point in time.
 */
final readonly class Evaluation
{
    public function __construct(
        public Decision $decision,
        public int $currentAge,
        public Lifetime $lifetime,
        /** Seconds a cache may serve the response on an origin error (RFC 5861 stale-if-error); 0 when not allowed. */
        public int $staleIfErrorRemaining,
        /** Seconds left in the stale-while-revalidate window from now; 0 when not applicable. */
        public int $staleWhileRevalidateRemaining,
        /** Seconds the entry is still useful from now (fresh + stale windows); handy as a storage TTL. */
        public int $retainFor,
    ) {
    }

    /**
     * Seconds of freshness left (negative once stale).
     */
    public function ttl(): int
    {
        return $this->lifetime->seconds - $this->currentAge;
    }

    public function isFresh(): bool
    {
        return $this->ttl() > 0;
    }

    /**
     * Staleness in seconds (0 while fresh).
     */
    public function staleness(): int
    {
        return max(0, -$this->ttl());
    }

    /**
     * True when the stored response may be served if revalidation fails with a 5xx or network error.
     */
    public function canServeOnError(): bool
    {
        return $this->decision->canServeImmediately() || $this->staleIfErrorRemaining > 0;
    }

    /**
     * Value for the Age response header when serving this entry.
     */
    public function ageHeader(): string
    {
        return (string) $this->currentAge;
    }
}

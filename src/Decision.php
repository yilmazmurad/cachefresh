<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * What a cache may do with a stored response when a new request arrives.
 */
enum Decision: string
{
    /** The response is fresh and satisfies the request: serve it as is. */
    case Fresh = 'fresh';

    /** The response is stale, but the client accepts it (request max-stale). */
    case StaleAllowed = 'stale-allowed';

    /** Serve the stale response now and revalidate in the background (RFC 5861 stale-while-revalidate). */
    case StaleWhileRevalidate = 'stale-while-revalidate';

    /** The response must be validated with the origin (conditional request) before it is reused. */
    case Revalidate = 'revalidate';

    public function canServeImmediately(): bool
    {
        return self::Revalidate !== $this;
    }

    public function needsRevalidation(): bool
    {
        return self::Fresh !== $this && self::StaleAllowed !== $this;
    }
}

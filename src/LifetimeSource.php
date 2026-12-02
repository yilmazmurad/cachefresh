<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * Where a freshness lifetime came from (RFC 9111 §4.2.1 and §4.2.2).
 */
enum LifetimeSource: string
{
    case SMaxAge = 's-maxage';
    case MaxAge = 'max-age';
    case Expires = 'expires';
    case Heuristic = 'heuristic';
    case None = 'none';
}

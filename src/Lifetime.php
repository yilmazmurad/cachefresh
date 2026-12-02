<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * A freshness lifetime in seconds together with the rule that produced it.
 */
final readonly class Lifetime
{
    public function __construct(
        public int $seconds,
        public LifetimeSource $source,
    ) {
    }

    public function isExplicit(): bool
    {
        return LifetimeSource::Heuristic !== $this->source && LifetimeSource::None !== $this->source;
    }
}

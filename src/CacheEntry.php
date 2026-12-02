<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh;

/**
 * A stored (or about to be stored) response plus the timing data RFC 9111 needs.
 *
 * requestTime and responseTime are the local clock values (Unix seconds) at which
 * the request that produced the response was sent and the response was received.
 */
final readonly class CacheEntry
{
    public Headers $headers;

    public CacheControl $cacheControl;

    /**
     * @param Headers|array<string, string|int|list<string|int>> $headers
     */
    public function __construct(
        public int $status,
        Headers|array $headers,
        public int $requestTime,
        public int $responseTime,
    ) {
        if ($status < 100 || $status > 999) {
            throw new \InvalidArgumentException(\sprintf('Invalid HTTP status code %d.', $status));
        }
        if ($responseTime < $requestTime) {
            throw new \InvalidArgumentException('responseTime must not be earlier than requestTime.');
        }

        $this->headers = Headers::from($headers);
        $this->cacheControl = CacheControl::fromHeaders($this->headers);
    }

    /**
     * Convenience constructor for a response received "instantly" at the given time.
     *
     * @param Headers|array<string, string|int|list<string|int>> $headers
     */
    public static function receivedAt(int $status, Headers|array $headers, int $time): self
    {
        return new self($status, $headers, $time, $time);
    }

    /**
     * Value of the Date header, falling back to responseTime when missing or invalid.
     */
    public function dateValue(): int
    {
        $date = $this->headers->first('date');
        $parsed = null === $date ? null : HttpDate::parse($date, $this->responseTime);

        return $parsed ?? $this->responseTime;
    }

    /**
     * Value of the Age header in seconds (0 when absent or invalid).
     */
    public function ageValue(): int
    {
        $age = $this->headers->first('age');
        if (null === $age) {
            return 0;
        }

        return CacheControl::parse('age='.trim($age))->deltaSeconds('age') ?? 0;
    }

    /**
     * Corrected initial age (RFC 9111 §4.2.3).
     */
    public function correctedInitialAge(): int
    {
        $apparentAge = max(0, $this->responseTime - $this->dateValue());
        $responseDelay = $this->responseTime - $this->requestTime;
        $correctedAgeValue = $this->ageValue() + $responseDelay;

        return max($apparentAge, $correctedAgeValue);
    }

    /**
     * Current age of the response at time $now (RFC 9111 §4.2.3).
     */
    public function currentAge(int $now): int
    {
        $residentTime = max(0, $now - $this->responseTime);

        return min($this->correctedInitialAge() + $residentTime, CacheControl::MAX_DELTA_SECONDS);
    }
}

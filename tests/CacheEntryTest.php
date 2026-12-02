<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh\Tests;

use PHPUnit\Framework\TestCase;
use Yilmazmurad\CacheFresh\CacheEntry;
use Yilmazmurad\CacheFresh\HttpDate;

final class CacheEntryTest extends TestCase
{
    private const int T = 1764694800; // 2025-12-02 17:00:00 UTC

    public function test_age_calculation_follows_rfc9111_section_4_2_3(): void
    {
        // Request sent at T, response received at T+2. Origin Date is T-10 (clock skew / transit),
        // and an upstream cache reported Age: 5.
        $entry = new CacheEntry(200, ['Date' => HttpDate::format(self::T - 10), 'Age' => '5'], self::T, self::T + 2);

        self::assertSame(self::T - 10, $entry->dateValue());
        self::assertSame(5, $entry->ageValue());
        // apparent_age = 12, corrected_age_value = 5 + 2 = 7 -> max = 12
        self::assertSame(12, $entry->correctedInitialAge());
        // resident_time = 100
        self::assertSame(112, $entry->currentAge(self::T + 102));
    }

    public function test_age_header_wins_when_larger_than_apparent_age(): void
    {
        $entry = new CacheEntry(200, ['Date' => HttpDate::format(self::T), 'Age' => '300'], self::T, self::T + 1);
        self::assertSame(301, $entry->correctedInitialAge());
    }

    public function test_missing_or_invalid_headers_fall_back_safely(): void
    {
        $entry = CacheEntry::receivedAt(200, ['Date' => 'yesterday', 'Age' => '-4'], self::T);

        self::assertSame(self::T, $entry->dateValue());
        self::assertSame(0, $entry->ageValue());
        self::assertSame(0, $entry->correctedInitialAge());
        self::assertSame(0, $entry->currentAge(self::T - 50), 'clock going backwards never yields negative age');
        self::assertSame(0, CacheEntry::receivedAt(200, [], self::T)->ageValue());
    }

    public function test_date_in_the_future_does_not_create_negative_age(): void
    {
        $entry = CacheEntry::receivedAt(200, ['Date' => HttpDate::format(self::T + 3600)], self::T);
        self::assertSame(0, $entry->correctedInitialAge());
    }

    public function test_exposes_parsed_cache_control(): void
    {
        $entry = CacheEntry::receivedAt(200, ['Cache-Control' => 'max-age=60'], self::T);
        self::assertSame(60, $entry->cacheControl->maxAge());
        self::assertSame('max-age=60', $entry->headers->first('cache-control'));
    }

    public function test_rejects_invalid_status(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CacheEntry(42, [], self::T, self::T);
    }

    public function test_rejects_response_before_request(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CacheEntry(200, [], self::T, self::T - 1);
    }
}

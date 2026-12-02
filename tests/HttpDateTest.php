<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yilmazmurad\CacheFresh\HttpDate;

final class HttpDateTest extends TestCase
{
    private const int SAMPLE = 784111777; // Sun, 06 Nov 1994 08:49:37 GMT

    public function test_parses_imf_fixdate(): void
    {
        self::assertSame(self::SAMPLE, HttpDate::parse('Sun, 06 Nov 1994 08:49:37 GMT'));
    }

    public function test_parses_rfc850_with_two_digit_year(): void
    {
        self::assertSame(self::SAMPLE, HttpDate::parse('Sunday, 06-Nov-94 08:49:37 GMT', 1700000000));
    }

    public function test_rfc850_year_in_the_near_future_stays_in_current_century(): void
    {
        // Reference year 2026: "30" -> 2030 (not more than 50 years ahead).
        $parsed = HttpDate::parse('Wednesday, 06-Nov-30 08:49:37 GMT', 1795000000);
        self::assertNotNull($parsed);
        self::assertSame('2030', gmdate('Y', $parsed));
    }

    public function test_parses_asctime_with_space_padded_day(): void
    {
        self::assertSame(self::SAMPLE, HttpDate::parse('Sun Nov  6 08:49:37 1994'));
    }

    public function test_formats_as_imf_fixdate(): void
    {
        self::assertSame('Sun, 06 Nov 1994 08:49:37 GMT', HttpDate::format(self::SAMPLE));
    }

    public function test_round_trip(): void
    {
        $now = 1764694800;
        self::assertSame($now, HttpDate::parse(HttpDate::format($now)));
    }

    #[DataProvider('invalidDates')]
    public function test_rejects_invalid_values(string $value): void
    {
        self::assertNull(HttpDate::parse($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDates(): iterable
    {
        yield 'zero' => ['0'];
        yield 'empty' => [''];
        yield 'iso8601' => ['1994-11-06T08:49:37Z'];
        yield 'bad month' => ['Sun, 06 Foo 1994 08:49:37 GMT'];
        yield 'feb 30' => ['Sun, 30 Feb 1994 08:49:37 GMT'];
        yield 'hour 25' => ['Sun, 06 Nov 1994 25:49:37 GMT'];
        yield 'not GMT' => ['Sun, 06 Nov 1994 08:49:37 UTC'];
        yield 'lowercase' => ['sun, 06 nov 1994 08:49:37 gmt'];
    }
}

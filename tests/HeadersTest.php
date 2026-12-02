<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh\Tests;

use PHPUnit\Framework\TestCase;
use Yilmazmurad\CacheFresh\Headers;

final class HeadersTest extends TestCase
{
    public function test_is_case_insensitive_and_accepts_psr7_shape(): void
    {
        $headers = Headers::from(['Cache-Control' => ['max-age=60', 'public'], 'AGE' => 5]);

        self::assertTrue($headers->has('cache-control'));
        self::assertSame('max-age=60', $headers->first('CACHE-CONTROL'));
        self::assertSame('max-age=60, public', $headers->line('Cache-Control'));
        self::assertSame(['5'], $headers->values('age'));
        self::assertNull($headers->first('expires'));
        self::assertNull($headers->line('expires'));
        self::assertSame([], $headers->values('expires'));
    }

    public function test_from_returns_same_instance(): void
    {
        $headers = Headers::from(['a' => 'b']);
        self::assertSame($headers, Headers::from($headers));
    }
}

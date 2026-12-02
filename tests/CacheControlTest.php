<?php

declare(strict_types=1);

namespace Yilmazmurad\CacheFresh\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yilmazmurad\CacheFresh\CacheControl;

final class CacheControlTest extends TestCase
{
    public function test_parses_common_response_directives(): void
    {
        $cc = CacheControl::parse('public, max-age=3600, s-maxage=600, stale-while-revalidate=30, stale-if-error=86400, immutable');

        self::assertTrue($cc->isPublic());
        self::assertSame(3600, $cc->maxAge());
        self::assertSame(600, $cc->sMaxAge());
        self::assertSame(30, $cc->staleWhileRevalidate());
        self::assertSame(86400, $cc->staleIfError());
        self::assertTrue($cc->immutable());
        self::assertFalse($cc->noStore());
        self::assertFalse($cc->noCache());
    }

    public function test_directive_names_are_case_insensitive(): void
    {
        $cc = CacheControl::parse('No-Store, MAX-AGE=10');
        self::assertTrue($cc->noStore());
        self::assertSame(10, $cc->maxAge());
        self::assertTrue($cc->has('NO-STORE'));
    }

    public function test_first_occurrence_wins_across_lines(): void
    {
        $cc = CacheControl::parse(['max-age=10', 'max-age=20, private']);
        self::assertSame(10, $cc->maxAge());
        self::assertTrue($cc->isPrivate());
    }

    public function test_quoted_strings_with_commas_and_escapes(): void
    {
        $cc = CacheControl::parse('private="set-cookie, x-user", no-cache="x-a", ext="a \\"b\\" c"');

        self::assertSame(['set-cookie', 'x-user'], $cc->privateFields());
        self::assertSame(['x-a'], $cc->noCacheFields());
        self::assertFalse($cc->noCache(), 'qualified no-cache is not the unqualified form');
        self::assertSame('a "b" c', $cc->get('ext'));
    }

    public function test_accepts_quoted_delta_seconds(): void
    {
        self::assertSame(60, CacheControl::parse('max-age="60"')->maxAge());
    }

    #[DataProvider('invalidDeltas')]
    public function test_invalid_delta_seconds_are_null(string $header): void
    {
        self::assertNull(CacheControl::parse($header)->maxAge());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDeltas(): iterable
    {
        yield 'negative' => ['max-age=-1'];
        yield 'float' => ['max-age=1.5'];
        yield 'missing value' => ['max-age'];
        yield 'empty value' => ['max-age='];
        yield 'letters' => ['max-age=abc'];
    }

    public function test_huge_delta_seconds_are_clamped(): void
    {
        self::assertSame(CacheControl::MAX_DELTA_SECONDS, CacheControl::parse('max-age=99999999999999999999')->maxAge());
        self::assertSame(0, CacheControl::parse('max-age=000')->maxAge());
        self::assertSame(7, CacheControl::parse('max-age=007')->maxAge());
    }

    public function test_skips_malformed_members(): void
    {
        $cc = CacheControl::parse(',, max-age=5 ,"oops", =x, a b, no-store,');
        self::assertSame(['max-age' => '5', 'no-store' => true], $cc->toArray());
    }

    public function test_request_directives(): void
    {
        $cc = CacheControl::parse('max-stale, min-fresh=5, only-if-cached, no-transform');
        self::assertSame(CacheControl::MAX_DELTA_SECONDS, $cc->maxStale());
        self::assertSame(5, $cc->minFresh());
        self::assertTrue($cc->onlyIfCached());
        self::assertTrue($cc->noTransform());
        self::assertSame(30, CacheControl::parse('max-stale=30')->maxStale());
        self::assertNull(CacheControl::empty()->maxStale());
    }

    public function test_revalidation_flags(): void
    {
        $cc = CacheControl::parse('must-revalidate, proxy-revalidate, must-understand, no-cache');
        self::assertTrue($cc->mustRevalidate());
        self::assertTrue($cc->proxyRevalidate());
        self::assertTrue($cc->mustUnderstand());
        self::assertTrue($cc->noCache());
        self::assertSame([], $cc->noCacheFields());
    }

    public function test_builder_serialises_canonically(): void
    {
        $cc = CacheControl::empty()
            ->withPublic()
            ->withMaxAge(60)
            ->withSMaxAge(300)
            ->withStaleWhileRevalidate(30)
            ->withStaleIfError(600)
            ->withImmutable();

        self::assertSame('public, max-age=60, s-maxage=300, stale-while-revalidate=30, stale-if-error=600, immutable', (string) $cc);
    }

    public function test_private_and_public_are_mutually_exclusive_in_builder(): void
    {
        $cc = CacheControl::empty()->withPublic()->withPrivate(['Set-Cookie']);
        self::assertSame('private="set-cookie"', $cc->toString());
        self::assertSame('public', $cc->withPublic()->toString());
    }

    public function test_field_lists_are_quoted_and_deduplicated(): void
    {
        $cc = CacheControl::empty()->withNoCache(['Set-Cookie', 'x-a', 'set-cookie'])->withNoStore()->withMustRevalidate();
        self::assertSame('no-cache="set-cookie, x-a", no-store, must-revalidate', $cc->toString());
        self::assertSame('no-cache', CacheControl::empty()->withNoCache()->toString());
    }

    public function test_from_array_and_extensions(): void
    {
        $cc = CacheControl::fromArray([
            'max-age' => 10,
            'no-store' => false,
            'x-ext' => 'hello world',
            'x-token' => 'abc',
            'private' => ['authorization'],
            'flag' => true,
            'gone' => null,
        ]);

        self::assertSame('max-age=10, x-ext="hello world", x-token=abc, private="authorization", flag', $cc->toString());
    }

    public function test_with_replaces_and_without_removes(): void
    {
        $cc = CacheControl::parse('max-age=10, no-store');
        $changed = $cc->withMaxAge(20)->without('no-store');

        self::assertSame('max-age=10, no-store', $cc->toString(), 'original is immutable');
        self::assertSame('max-age=20', $changed->toString());
        self::assertFalse($changed->isEmpty());
        self::assertTrue(CacheControl::empty()->isEmpty());
    }

    public function test_round_trip_parse_and_serialise(): void
    {
        $header = 'private="set-cookie", max-age=0, must-revalidate, x-note="a, b"';
        self::assertSame($header, CacheControl::parse($header)->toString());
        self::assertSame($header, CacheControl::parse(CacheControl::parse($header)->toString())->toString());
    }

    public function test_reads_from_headers(): void
    {
        $cc = CacheControl::fromHeaders(['cache-control' => ['public', 'max-age=5']]);
        self::assertTrue($cc->isPublic());
        self::assertSame(5, $cc->maxAge());
    }

    public function test_rejects_negative_delta(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheControl::empty()->withMaxAge(-1);
    }

    public function test_rejects_non_numeric_delta_string(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheControl::empty()->with('max-age', 'soon');
    }

    public function test_rejects_invalid_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheControl::empty()->with('bad name');
    }

    public function test_rejects_invalid_field_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheControl::empty()->withPrivate(['bad field']);
    }

    public function test_clamps_huge_builder_values(): void
    {
        self::assertSame('max-age=2147483648', CacheControl::empty()->withMaxAge(\PHP_INT_MAX)->toString());
    }
}

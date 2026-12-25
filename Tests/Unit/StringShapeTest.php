<?php
declare(strict_types=1);

namespace Flownative\Sentry\Tests\Unit;

/*
 * This file is part of the Flownative.Sentry package.
 *
 * (c) Robert Lemke, Flownative GmbH - www.flownative.com
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Flownative\Sentry\StringShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StringShapeTest extends TestCase
{
    public function testAnOrdinaryStringIsDescribedByLengthAndEncoding(): void
    {
        self::assertStringStartsWith('5 characters, 7 bytes, UTF-8', StringShape::of('Grüße'));
    }

    public function testUnusualCodePointsAreNamedOnceEach(): void
    {
        self::assertStringEndsWith('unusual U+0009 U+200B U+2028', StringShape::of("a\tb\u{200B}\u{200B}\u{2028}c"));
    }

    public function testInvalidUtf8IsCountedInBytesOnly(): void
    {
        self::assertSame('3 bytes, not valid UTF-8', StringShape::of("a\xC3\x28"));
    }

    public function testManyUnusualCodePointsAreCut(): void
    {
        $value = implode('', array_map(static fn (int $codePoint): string => mb_chr($codePoint, 'UTF-8'), range(1, 12)));

        self::assertStringEndsWith('U+000A and 2 more', StringShape::of($value));
    }

    #[DataProvider('stringsAroundTheLimit')]
    public function testTheNormalizationFormIsNamedUpToTheLimit(string $value, string $expectedShape): void
    {
        self::requireIntl();

        self::assertSame($expectedShape, StringShape::of($value));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function stringsAroundTheLimit(): array
    {
        return [
            'empty' => ['', '0 characters, 0 bytes, UTF-8, NFC'],
            'below, composed' => [str_repeat('ü', 999), '999 characters, 1998 bytes, UTF-8, NFC'],
            'below, decomposed' => [str_repeat('a', 997) . "u\u{0308}", '999 characters, 1000 bytes, UTF-8, not NFC'],
            'at, composed' => [str_repeat('ü', 1000), '1000 characters, 2000 bytes, UTF-8, NFC'],
            'at, decomposed' => [str_repeat('a', 998) . "u\u{0308}", '1000 characters, 1001 bytes, UTF-8, not NFC'],
            'above, composed' => [str_repeat('ü', 1001), '1001 characters, 2002 bytes, UTF-8, NFC not checked'],
            'above, decomposed' => [str_repeat('a', 999) . "u\u{0308}", '1001 characters, 1002 bytes, UTF-8, NFC not checked'],
            'above, unusual' => [str_repeat('a', 1000) . "\u{200B}", '1001 characters, 1003 bytes, UTF-8, NFC not checked, unusual U+200B'],
        ];
    }

    public function testAStringAboveTheLimitIsNotHandedToTheNormalizer(): void
    {
        self::requireIntl();

        self::assertTrue(self::callsNormalizer(static fn (): string => StringShape::of(str_repeat('a', 1000))));
        self::assertFalse(self::callsNormalizer(static fn (): string => StringShape::of(str_repeat('a', 1001))));
    }

    /**
     * The Normalizer resets the last intl error on every call, so an error set before remains only if it was not called.
     */
    private static function callsNormalizer(callable $call): bool
    {
        \Normalizer::normalize("\xff");
        $error = intl_get_error_code();
        self::assertNotSame(0, $error);
        $call();

        return intl_get_error_code() !== $error;
    }

    private static function requireIntl(): void
    {
        if (!extension_loaded('intl')) {
            self::markTestSkipped('The normalization form is only described with ext-intl.');
        }
    }
}

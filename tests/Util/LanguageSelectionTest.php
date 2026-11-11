<?php

declare(strict_types=1);

namespace App\Tests\Util;

use App\Util\LanguageSelection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
final class LanguageSelectionTest extends TestCase
{
    public function testNormalizeAcceptsScalarAndCommaSeparatedValues(): void
    {
        self::assertSame(['de'], LanguageSelection::normalize('de'));
        self::assertSame(['de', 'en'], LanguageSelection::normalize('de,en'));
        self::assertSame(['de', 'en'], LanguageSelection::normalize(['de', 'en']));
        self::assertSame(['de', 'en'], LanguageSelection::normalize([' de ', 'en, de']));
    }

    public function testNormalizeDeduplicatesPreservingOrder(): void
    {
        self::assertSame(['en', 'de'], LanguageSelection::normalize(['en', 'de', 'en']));
        self::assertSame([], LanguageSelection::normalize(null));
        self::assertSame([], LanguageSelection::normalize([]));
        self::assertSame([], LanguageSelection::normalize(' , '));
    }

    public function testIsValidAcceptsScalarNullableAndLists(): void
    {
        self::assertTrue(LanguageSelection::isValid(null));
        self::assertTrue(LanguageSelection::isValid('de'));
        self::assertTrue(LanguageSelection::isValid('de,en'));
        self::assertTrue(LanguageSelection::isValid(['de', 'en']));
        self::assertTrue(LanguageSelection::isValid(['de,en']));
        self::assertTrue(LanguageSelection::isValid('de-CH'));
    }

    public function testIsValidRejectsEmptyAndNonListShapes(): void
    {
        self::assertFalse(LanguageSelection::isValid(''));
        self::assertFalse(LanguageSelection::isValid([]));
        self::assertFalse(LanguageSelection::isValid(['de' => 'en']));
        self::assertFalse(LanguageSelection::isValid(['de', '']));
        self::assertFalse(LanguageSelection::isValid(['de', 1]));
        self::assertFalse(LanguageSelection::isValid(1));
        self::assertFalse(LanguageSelection::isValid('de en'));
        self::assertFalse(LanguageSelection::isValid('de,,en'));
    }
}

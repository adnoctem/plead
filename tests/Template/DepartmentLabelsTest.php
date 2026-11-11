<?php

declare(strict_types=1);

namespace App\Tests\Template;

use App\Template\DepartmentLabels;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
final class DepartmentLabelsTest extends TestCase
{
    public function testFindMatchesGermanLabelCaseInsensitivelyAndTrimmed(): void
    {
        $labels = new DepartmentLabels([
            ['de' => 'Verkauf', 'en' => 'Sales'],
            ['de' => 'Geschäftsleitung', 'en' => 'Management'],
        ]);

        self::assertSame(['de' => 'Verkauf', 'en' => 'Sales'], $labels->find('Verkauf'));
        self::assertSame(['de' => 'Verkauf', 'en' => 'Sales'], $labels->find('  verkauf '));
        self::assertSame(['de' => 'Geschäftsleitung', 'en' => 'Management'], $labels->find('GESCHÄFTSLEITUNG'));
        self::assertNull($labels->find('Marketing'));
        self::assertNull($labels->find(''));
    }

    public function testIsValidAcceptsLocaleMapsWithAGermanLabel(): void
    {
        self::assertTrue(DepartmentLabels::isValid([
            ['de' => 'Verkauf', 'en' => 'Sales'],
            ['de' => 'IT', 'en' => 'IT', 'fr' => 'Informatique'],
        ]));
        self::assertTrue(DepartmentLabels::isValid([]));
    }

    public function testIsValidRejectsMissingDuplicateAndNonStringLabels(): void
    {
        self::assertFalse(DepartmentLabels::isValid([['en' => 'Sales']]));
        self::assertFalse(DepartmentLabels::isValid([['de' => '']]));
        self::assertFalse(DepartmentLabels::isValid([
            ['de' => 'Verkauf', 'en' => 'Sales'],
            ['de' => 'verkauf', 'en' => 'Distribution'],
        ]));
        self::assertFalse(DepartmentLabels::isValid([['de' => 'Verkauf', 'en' => '']]));
        self::assertFalse(DepartmentLabels::isValid(['Verkauf']));
        self::assertFalse(DepartmentLabels::isValid(['de' => 'Verkauf']));
    }
}

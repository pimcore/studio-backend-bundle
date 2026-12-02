<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Schema\Label;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapConfirm;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelLocaleMapForget;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;

/**
 * What a client may send about a label column: the column as the file spells it, never its
 * canonical form, and never nothing.
 *
 * @internal
 */
final class LabelLocaleMapConfirmTest extends Unit
{
    private const string SOURCE_COLUMN = 'DESCRIPTION_DE';

    private const string GERMAN = 'de';

    public function testTheColumnAndTheLanguageAreTrimmed(): void
    {
        $parameters = new LabelLocaleMapConfirm(
            ' ' . self::SOURCE_COLUMN . "\n",
            "\t" . self::GERMAN . ' '
        );

        $this->assertSame(self::SOURCE_COLUMN, $parameters->getSourceColumn());
        $this->assertSame(self::GERMAN, $parameters->getLanguage());
    }

    /**
     * @dataProvider blankProvider
     */
    public function testAConfirmationWithoutAColumnIsRefused(string $sourceColumn): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LabelLocaleMapConfirm($sourceColumn, self::GERMAN);
    }

    /**
     * @dataProvider blankProvider
     */
    public function testAConfirmationWithoutALanguageIsRefused(string $language): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LabelLocaleMapConfirm(self::SOURCE_COLUMN, $language);
    }

    /**
     * @dataProvider blankProvider
     */
    public function testAForgetWithoutAColumnIsRefused(string $sourceColumn): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LabelLocaleMapForget($sourceColumn);
    }

    public function testAForgetTrimsTheColumn(): void
    {
        $this->assertSame(
            self::SOURCE_COLUMN,
            (new LabelLocaleMapForget('  ' . self::SOURCE_COLUMN . ' '))->getSourceColumn()
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blankProvider(): array
    {
        return [
            'empty string' => [''],
            'spaces' => ['   '],
            'newline and tab' => ["\n\t"],
        ];
    }
}

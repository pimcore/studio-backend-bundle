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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelWrite;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;

/**
 * @internal
 */
final class LabelWriteTest extends Unit
{
    private const string LANGUAGE_DE = 'de';

    private const string TITLE_DE = 'Gewicht';

    public function testTheTextsAreTrimmed(): void
    {
        $entry = new LabelWrite(' ' . self::LANGUAGE_DE . ' ', '  ' . self::TITLE_DE . "\n", "\tDas Gewicht ");

        $this->assertSame(self::LANGUAGE_DE, $entry->getLanguage());
        $this->assertSame(self::TITLE_DE, $entry->getTitle());
        $this->assertSame('Das Gewicht', $entry->getDescription());
    }

    /**
     * The resolver skips an empty string as it skips NULL, so an empty text is reported as absent:
     * nothing downstream can then store a row that says a translation exists when none does.
     *
     * @dataProvider emptyTextProvider
     */
    public function testAnEmptyTextIsReportedAsAbsent(?string $text): void
    {
        $entry = new LabelWrite(self::LANGUAGE_DE, $text, $text);

        $this->assertNull($entry->getTitle());
        $this->assertNull($entry->getDescription());
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function emptyTextProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'spaces' => ['   '],
            'newline and tab' => ["\n\t"],
        ];
    }

    /**
     * @dataProvider emptyLanguageProvider
     */
    public function testAnEntryWithoutALanguageIsRefused(string $language): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LabelWrite($language, self::TITLE_DE);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function emptyLanguageProvider(): array
    {
        return [
            'empty string' => [''],
            'spaces' => ['  '],
        ];
    }
}

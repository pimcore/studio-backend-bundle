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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelWrite;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use function array_map;

/**
 * @internal
 */
final class LabelsUpdateTest extends Unit
{
    private const string LANGUAGE_DE = 'de';

    public function testAnEmptyBodyNamesNoLanguage(): void
    {
        $this->assertSame([], (new LabelsUpdate())->getLabels());
    }

    /**
     * Two entries for one language would make the order of the body decide what is stored, and a
     * dialog that renders each language once can never mean it.
     */
    public function testALanguageNamedTwiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, 'Gewicht'),
            new LabelWrite(' ' . self::LANGUAGE_DE, 'Bauhöhe'),
        ]);
    }

    public function testTwoLanguagesPassThroughInOrder(): void
    {
        $body = new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, 'Gewicht'),
            new LabelWrite('en', 'Weight'),
        ]);

        $this->assertSame([self::LANGUAGE_DE, 'en'], array_map(
            static fn (LabelWrite $entry): string => $entry->getLanguage(),
            $body->getLabels()
        ));
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactDocument;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;

/**
 * A document declares the label columns its entries carry, and an apply binds, writes and reports
 * by the declared list alone. The two halves coming apart is what this answers for.
 *
 * @internal
 */
final class ArtifactDocumentTest extends Unit
{
    private const string STORE_IDENTIFIER = '01STORE';

    private const string STORE_NAME = 'ETIM';

    private const string GROUP_IDENTIFIER = '01GROUP';

    private const string KEY_IDENTIFIER = '01KEY';

    private const string DECLARED_COLUMN = 'DESCRIPTION_DE';

    private const string DROPPED_COLUMN = 'fr-FR';

    public function testADocumentThatDeclaresEveryColumnItsEntriesCarryHasNoneUndeclared(): void
    {
        $document = $this->createDocument([self::DECLARED_COLUMN, self::DROPPED_COLUMN]);

        $this->assertSame([], $document->findUndeclaredLabelColumns());
    }

    /**
     * The columns are found at every level a label row addresses, the store entry included, and
     * each is named once however many entries carry it.
     */
    public function testEveryColumnTheEntriesCarryAndTheDocumentDoesNotDeclareIsFoundOnce(): void
    {
        $document = $this->createDocument([]);

        $this->assertSame(
            [self::DROPPED_COLUMN, self::DECLARED_COLUMN],
            $document->findUndeclaredLabelColumns()
        );
    }

    public function testOnlyTheColumnsTheDocumentLeavesOutAreNamed(): void
    {
        $document = $this->createDocument([self::DECLARED_COLUMN]);

        $this->assertSame([self::DROPPED_COLUMN], $document->findUndeclaredLabelColumns());
    }

    /**
     * A numeric column name arrives as an integer array key and is still answered as the string the
     * report and the locale map hold it under.
     */
    public function testANumericColumnIsNamedAsAString(): void
    {
        $document = new ArtifactDocument(
            self::STORE_IDENTIFIER,
            self::STORE_NAME,
            null,
            [],
            [],
            [ArtifactField::LABELS->value => ['4' => [ArtifactField::TITLE->value => 'ETIM']]]
        );

        $this->assertSame(['4'], $document->findUndeclaredLabelColumns());
    }

    public function testADocumentThatCarriesNoLabelAtAllNamesNothing(): void
    {
        $document = new ArtifactDocument(self::STORE_IDENTIFIER, self::STORE_NAME, null, []);

        $this->assertSame([], $document->findUndeclaredLabelColumns());
    }

    /**
     * One store label and one group label, under the two columns, with the declared list handed in
     * so that a test can take it apart from what the entries carry.
     *
     * @param list<string> $labelColumns
     */
    private function createDocument(array $labelColumns): ArtifactDocument
    {
        return new ArtifactDocument(
            self::STORE_IDENTIFIER,
            self::STORE_NAME,
            null,
            [
                ArtifactSection::GROUPS->value => [
                    self::GROUP_IDENTIFIER => [
                        ArtifactField::IDENTIFIER->value => self::GROUP_IDENTIFIER,
                        ArtifactField::LABELS->value => [
                            self::DROPPED_COLUMN => [ArtifactField::TITLE->value => 'Mesures'],
                        ],
                    ],
                ],
                ArtifactSection::KEYS->value => [
                    self::KEY_IDENTIFIER => [
                        ArtifactField::IDENTIFIER->value => self::KEY_IDENTIFIER,
                        ArtifactField::LABELS->value => [
                            self::DROPPED_COLUMN => [ArtifactField::TITLE->value => 'Poids'],
                        ],
                    ],
                ],
            ],
            $labelColumns,
            [
                ArtifactField::IDENTIFIER->value => self::STORE_IDENTIFIER,
                ArtifactField::LABELS->value => [
                    self::DECLARED_COLUMN => [ArtifactField::TITLE->value => 'ETIM DE'],
                ],
            ]
        );
    }
}

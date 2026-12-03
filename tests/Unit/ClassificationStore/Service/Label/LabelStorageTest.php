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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelStorage;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Repository\ListingDatabaseStubTrait;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function array_map;

/**
 * @internal
 */
final class LabelStorageTest extends Unit
{
    use ListingDatabaseStubTrait;

    private const int ENTITY_ID = 42;

    private const string LANGUAGE_OVERLENGTH = 'zh_Hant_TW_x_priv';

    public function testTheEntityIsReadInOneScopedStatementOrderedByLanguage(): void
    {
        $this->stubDatabaseReturning([
            $this->createRow('de', 'Gewicht', 'Das Gewicht'),
            $this->createRow('en', 'Weight', null),
        ]);

        $labels = (new LabelStorage())->getByEntity(LabelEntityType::Key, self::ENTITY_ID);

        $query = $this->getExecutedQuery();
        $this->assertStringContainsString('`entityType` = :entityType', $query);
        $this->assertStringContainsString('`entityId` = :entityId', $query);
        $this->assertStringEndsWith(' ORDER BY `language` ASC', $query);

        $this->assertSame(
            ['de', 'en'],
            array_map(static fn (Label $label): string => $label->getLanguage(), $labels)
        );
    }

    /**
     * A cleared column comes back cleared rather than as an empty string, so a caller cannot report
     * a translation the table does not carry.
     */
    public function testAClearedColumnIsReadBackAsAbsent(): void
    {
        $this->stubDatabaseReturning([$this->createRow('de', 'Gewicht', null)]);

        $label = (new LabelStorage())->getByEntity(LabelEntityType::Key, self::ENTITY_ID)[0];

        $this->assertSame('Gewicht', $label->getTitle());
        $this->assertNull($label->getDescription());
    }

    /**
     * The locale is stored verbatim, so a write for one the installation has not enabled is kept.
     * The one language rule there is, is a length one: strict SQL mode is off in the default
     * connection, so a locale too long for the column would be written truncated and never found
     * again under the real one. It is refused as a bad argument rather than as a server error.
     */
    public function testALocaleTooLongForTheColumnIsRefusedRatherThanTruncated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new LabelStorage())->write(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_OVERLENGTH, 'Gewicht', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function createRow(string $language, ?string $title, ?string $description): array
    {
        return [
            'entityType' => LabelEntityType::Key->value,
            'entityId' => self::ENTITY_ID,
            'language' => $language,
            'title' => $title,
            'description' => $description,
        ];
    }
}

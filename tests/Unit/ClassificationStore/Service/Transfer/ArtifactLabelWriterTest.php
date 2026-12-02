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
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyContext;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactLabelWriter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBinding;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnBindings;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelColumnInference;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\LabelPersisterInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function sprintf;

/**
 * Only a bound column is written, and a dry run writes nothing at all.
 *
 * @internal
 */
final class ArtifactLabelWriterTest extends Unit
{
    private const int ENTITY_ID = 11;

    private const string GERMAN = 'de';

    private const string BOUND_COLUMN = 'DESCRIPTION_DE';

    private const string UNBOUND_COLUMN = 'BE';

    private const string TITLE = 'Gewicht';

    /**
     * @var list<string>
     */
    private array $written = [];

    public function testOnlyABoundColumnIsWritten(): void
    {
        $writer = $this->createWriter();

        $writer->writeLabels($this->createContext(), ArtifactSection::KEYS, self::ENTITY_ID, $this->createEntry());

        $this->assertSame(
            [sprintf('key:%d:%s:%s:Weight in kg', self::ENTITY_ID, self::GERMAN, self::TITLE)],
            $this->written
        );
    }

    public function testADryRunWritesNoLabel(): void
    {
        $writer = $this->createWriter();

        $writer->writeLabels(
            $this->createContext(dryRun: true),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            $this->createEntry()
        );

        $this->assertSame([], $this->written);
    }

    /**
     * Each level is addressed as the label entity it is, so that a group label and a key label of
     * the same row id stay apart.
     */
    public function testEachSectionIsWrittenUnderItsOwnEntityType(): void
    {
        $sections = [
            ArtifactSection::STORE->value => LabelEntityType::Store,
            ArtifactSection::SUB_GROUPS->value => LabelEntityType::SubGroup,
            ArtifactSection::COLLECTIONS->value => LabelEntityType::Collection,
            ArtifactSection::GROUPS->value => LabelEntityType::Group,
            ArtifactSection::KEYS->value => LabelEntityType::Key,
        ];

        foreach ($sections as $section => $entityType) {
            $this->written = [];
            $this->createWriter()->writeLabels(
                $this->createContext(),
                ArtifactSection::from($section),
                self::ENTITY_ID,
                $this->createEntry()
            );

            $this->assertSame(
                [sprintf('%s:%d:%s:%s:Weight in kg', $entityType->value, self::ENTITY_ID, self::GERMAN, self::TITLE)],
                $this->written
            );
        }
    }

    /**
     * A bound column that says nothing about this entry leaves no empty row behind.
     */
    public function testABoundColumnCarryingNothingWritesNoRow(): void
    {
        $writer = $this->createWriter();

        $writer->writeLabels(
            $this->createContext(),
            ArtifactSection::KEYS,
            self::ENTITY_ID,
            ['labels' => [self::BOUND_COLUMN => []]]
        );

        $this->assertSame([], $this->written);
    }

    private function createWriter(): ArtifactLabelWriter
    {
        return new ArtifactLabelWriter(new ArtifactParser(), $this->createPersister());
    }

    /**
     * @return array<string, mixed>
     */
    private function createEntry(): array
    {
        return [
            'labels' => [
                self::BOUND_COLUMN => ['title' => self::TITLE, 'description' => 'Weight in kg'],
                self::UNBOUND_COLUMN => ['title' => 'Вага'],
            ],
        ];
    }

    private function createContext(bool $dryRun = false): ApplyContext
    {
        $inference = new LabelColumnInference();
        $context = new ApplyContext($dryRun, new ApplyReport());
        $context->setLabelBindings(new LabelColumnBindings($inference, [
            $inference->canonicalize(self::BOUND_COLUMN) => LabelColumnBinding::bound(
                self::BOUND_COLUMN,
                self::GERMAN
            ),
            $inference->canonicalize(self::UNBOUND_COLUMN) => LabelColumnBinding::unmapped(self::UNBOUND_COLUMN),
        ]));

        return $context;
    }

    private function createPersister(): LabelPersisterInterface
    {
        return $this->makeEmpty(LabelPersisterInterface::class, [
            'persist' => function (
                LabelEntityType $entityType,
                int $entityId,
                string $language,
                ?string $title,
                ?string $description,
            ): void {
                $this->written[] = sprintf(
                    '%s:%d:%s:%s:%s',
                    $entityType->value,
                    $entityId,
                    $language,
                    (string) $title,
                    (string) $description
                );
            },
        ]);
    }
}

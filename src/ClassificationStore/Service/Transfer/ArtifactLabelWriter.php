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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * @internal
 */
final readonly class ArtifactLabelWriter implements ArtifactLabelWriterInterface
{
    /**
     * The label entity each section's entries are addressed as. The store is not among them: it
     * carries no `customMetadata` and so cannot carry a label pair, and its translated name is
     * only ever seen in the configuration list.
     */
    private const array SECTION_ENTITY_TYPES = [
        ArtifactSection::SUB_GROUPS->value => LabelEntityType::SubGroup,
        ArtifactSection::COLLECTIONS->value => LabelEntityType::Collection,
        ArtifactSection::GROUPS->value => LabelEntityType::Group,
        ArtifactSection::KEYS->value => LabelEntityType::Key,
    ];

    public function __construct(
        private ArtifactParserInterface $artifactParser,
        private LabelPersisterInterface $labelPersister,
        private OptionLabelPersisterInterface $optionLabelPersister,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function writeLabels(ApplyContext $context, ArtifactSection $section, int $entityId, array $entry): void
    {
        $entityType = self::SECTION_ENTITY_TYPES[$section->value] ?? null;

        if ($entityType === null || $context->isDryRun()) {
            return;
        }

        foreach ($this->artifactParser->readMetadataLabels($entry, $section) as $text) {
            // an upsert on (entityType, entityId, language), which is what lets per language imports compose
            $this->labelPersister->persist(
                $entityType,
                $entityId,
                $text->getLanguage(),
                $text->getTitle(),
                $text->getDescription()
            );
        }

        if ($section !== ArtifactSection::KEYS) {
            return;
        }

        foreach ($this->artifactParser->readOptionLabels($entry) as $optionValue => $texts) {
            foreach ($texts as $language => $label) {
                $this->optionLabelPersister->persist($entityId, (string) $optionValue, (string) $language, $label);
            }
        }
    }
}

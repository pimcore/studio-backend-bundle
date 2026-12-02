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
     * The label entity each section's entries are addressed as.
     */
    private const array SECTION_ENTITY_TYPES = [
        ArtifactSection::STORE->value => LabelEntityType::Store,
        ArtifactSection::SUB_GROUPS->value => LabelEntityType::SubGroup,
        ArtifactSection::COLLECTIONS->value => LabelEntityType::Collection,
        ArtifactSection::GROUPS->value => LabelEntityType::Group,
        ArtifactSection::KEYS->value => LabelEntityType::Key,
    ];

    public function __construct(
        private ArtifactParserInterface $artifactParser,
        private LabelPersisterInterface $labelPersister,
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

        $bindings = $context->getLabelBindings();

        foreach ($this->artifactParser->readLabels($entry) as $text) {
            $language = $bindings->languageOf($text->getSourceColumn());

            if ($language === null || $text->isEmpty()) {
                continue;
            }

            $this->labelPersister->persist(
                $entityType,
                $entityId,
                $language,
                $text->getTitle(),
                $text->getDescription()
            );
        }
    }
}

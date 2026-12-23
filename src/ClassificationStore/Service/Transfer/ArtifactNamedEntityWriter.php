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

use Closure;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactField;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_key_exists;

/**
 * Writes one entry of a section that carries a name, a description and pairs only - sub groups,
 * collections and groups - against the row it was matched to, or against none.
 *
 * @internal
 */
final readonly class ArtifactNamedEntityWriter implements ArtifactNamedEntityWriterInterface
{
    public function __construct(
        private ArtifactParserInterface $artifactParser,
        private ArtifactTargetMatcherInterface $matcher,
        private ApplyDiagnosticsInterface $diagnostics,
        private ApplyRefusalsInterface $refusals,
        private ArtifactLabelWriterInterface $labelWriter,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function write(
        ApplyContext $context,
        ArtifactSection $section,
        SubGroupConfig|CollectionConfig|GroupConfig|null $target,
        array $entry,
        Closure $save,
    ): void {
        $identifier = (string) $entry[ArtifactField::IDENTIFIER->value];
        $name = (string) $entry[ArtifactField::NAME->value];
        $description = $this->matcher->readNullableString($entry, ArtifactField::DESCRIPTION->value);
        $customMetadataSupplied = array_key_exists(ArtifactField::CUSTOM_METADATA->value, $entry);
        // the reserved label pairs are routed out here: the column is written wholesale, so leaving
        // them in would make a one language file replace the map and drop the other languages
        $customMetadata = $this->artifactParser->readCustomMetadata($entry, $section);
        $label = $this->diagnostics->label($section, $name);

        // the file declares it, which is what a reference to it from a later section asks about
        $context->plan($section, $identifier);

        $unchanged = $target !== null && $this->matcher->describesSameEntity(
            $target->getName(),
            $target->getDescription(),
            $name,
            $description,
            $target->getCustomMetadata(),
            $customMetadataSupplied,
            $customMetadata
        );

        $outcome = match (true) {
            $target === null => ApplyOutcome::CREATED,
            $target->getIdentifier() === null => ApplyOutcome::ADOPTED,
            $unchanged => ApplyOutcome::MATCHED_UNCHANGED,
            default => ApplyOutcome::UPDATED,
        };

        if ($this->refusals->refuseTakenName(
            $context,
            $section,
            $outcome,
            $name,
            $target === null ? null : new MatchedRow((int) $target->getId(), $target->getName()),
            $label,
            $identifier
        )) {
            return;
        }

        $context->record($outcome, $label);

        $id = $target?->getId();

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED && !$context->isDryRun()) {
            $id = $save(
                $target,
                $identifier,
                $name,
                $description,
                $customMetadataSupplied,
                $customMetadata
            );
        }

        if ($id !== null) {
            $context->register($section, $identifier, $id);
            $this->labelWriter->writeLabels($context, $section, $id, $entry);
        }
    }
}

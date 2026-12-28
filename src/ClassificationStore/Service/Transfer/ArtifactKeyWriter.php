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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SearchIndexRemapTriggerInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;

/**
 * Writes one key entry against the key row it was matched to, or against none.
 *
 * @internal
 */
final readonly class ArtifactKeyWriter implements ArtifactKeyWriterInterface
{
    public function __construct(
        private ArtifactParserInterface $artifactParser,
        private ArtifactTargetMatcherInterface $matcher,
        private ApplyDiagnosticsInterface $diagnostics,
        private ApplyRefusalsInterface $refusals,
        private ArtifactLabelWriterInterface $labelWriter,
        private KeyRepositoryInterface $keyRepository,
        private SearchIndexRemapTriggerInterface $searchIndexRemapTrigger,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function write(ApplyContext $context, ?KeyConfig $target, array $entry): void
    {
        $keyEntry = $this->artifactParser->readKeyEntry($entry);
        $label = $this->diagnostics->label(ArtifactSection::KEYS, $keyEntry->getName());

        // the file declares it, which is what a reference to it from a later section asks about
        $context->plan(ArtifactSection::KEYS, $keyEntry->getIdentifier());

        if (!$keyEntry->isEnabled()) {
            $context->markKeyDisabled($keyEntry->getIdentifier());
        }

        $outcome = match (true) {
            $target === null => ApplyOutcome::CREATED,
            $target->getIdentifier() === null => ApplyOutcome::ADOPTED,
            $this->matcher->describesSameKey($target, $keyEntry) => ApplyOutcome::MATCHED_UNCHANGED,
            default => ApplyOutcome::UPDATED,
        };

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED
            && $target !== null
            && !$keyEntry->isEnabled()
            && $this->refusals->refuseDisablingAnAssignedKey($context, $target, $keyEntry->getName())) {
            return;
        }

        // core's order: withdrawn, then the delegate, then what the engine holds, then what it addresses
        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED
            && ($this->refusals->refuseWithdrawnKeyType($context, $target, $keyEntry, $label)
                || $this->refusals->refuseDelegateThatIsNotAKeyType($context, $keyEntry, $label)
                || $this->refusals->refuseKeyTypeTheEngineCannotHold($context, $keyEntry, $label)
                || $this->refusals->refuseDeclarationTheEngineCannotAddress($context, $target, $keyEntry, $label))) {
            return;
        }

        $context->record($outcome, $label);

        $id = $target?->getId();

        if ($outcome !== ApplyOutcome::MATCHED_UNCHANGED && !$context->isDryRun()) {
            $write = $this->keyRepository->saveFromArtifact($target, (int) $context->getStoreId(), $keyEntry);
            $saved = $write->getConfig();
            $id = $saved->getId();

            // a key the file creates is in no mapping yet and holds no value, so it changes no index
            if ($outcome !== ApplyOutcome::CREATED) {
                // the definition the row carried when the write took its lock, never the one this
                // instance held before the apply read the rest of its sections: an apply runs long
                // enough for a key endpoint to have committed over it in between, and comparing
                // against the stale blob would drop that writer's flag change
                $this->searchIndexRemapTrigger->noteFlagChange(
                    $saved->getStoreId(),
                    $write->getDefinitionBefore(),
                    $saved->getDefinition()
                );
            }
        }

        if ($id !== null) {
            $context->register(ArtifactSection::KEYS, $keyEntry->getIdentifier(), $id);
            $this->labelWriter->writeLabels($context, ArtifactSection::KEYS, $id, $entry);
        }
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Document\Service;

use Pimcore\Bundle\StudioBackendBundle\Document\Data\EditableDataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SettingsNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentDetail;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\PageSnippetDraftData;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\Document as DocumentModel;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use function in_array;
use function is_array;
use function strtolower;

/**
 * @internal
 */
final readonly class DataService implements DataServiceInterface
{
    /**
     * Identity, placement and lock of a document are no settings, for any type adapter, custom ones included: they are
     * only changed through their own fields of an update, which check their permissions. Lowercase, as the settings are
     * applied through setters, whose names are case-insensitive; `values` would apply a nested list of setters.
     */
    private const array NON_SETTINGS_KEYS = ['id', 'key', 'parentid', 'locked', 'index', 'values'];

    public function __construct(
        private DocumentTypeServiceInterface $documentTypeService,
        private WorkflowDetailsServiceInterface $workflowDetailsService,
    ) {
    }

    public function setDocumentDetailData(
        DocumentDetail $document,
        DocumentModel $element,
        ?Version $documentVersion = null,
    ): void {
        $document->setHasWorkflowAvailable($this->workflowDetailsService->hasElementWorkflows($element));

        $adapter = $this->documentTypeService->tryTypeAdapter($document->getType());

        if ($adapter instanceof EditableDataNormalizerInterface) {
            $document->setEditableData($adapter->normalizeEditableData($element));
        }

        if ($adapter instanceof SettingsNormalizerInterface) {
            $document->setSettingsData($adapter->normalizeSettings($element));
        }

        if (method_exists($element, 'getMissingRequiredEditable')) {
            $document->setMissingRequiredEditable(
                $element->getMissingRequiredEditable() ?? false
            );
        }

        $document->setDraftData($this->getDraftData($element, $documentVersion));
    }

    public function updateDocumentData(
        DocumentModel $document,
        array $data,
        UserInterface $user
    ): void {
        $adapter = $this->documentTypeService->tryTypeAdapter($document->getType());
        if (!$adapter instanceof SetterDataInterface) {
            return;
        }

        $settingsKey = DocumentFieldKeys::SETTINGS_DATA->value;
        if (is_array($data[$settingsKey] ?? null)) {
            $data[$settingsKey] = $this->withoutNonSettings($data[$settingsKey]);
        }

        $adapter->setData($document, $data, $user);
    }

    private function withoutNonSettings(array $settings): array
    {
        return array_filter(
            $settings,
            static fn (int|string $name): bool => !in_array(
                strtolower((string) $name),
                self::NON_SETTINGS_KEYS,
                true
            ),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function getDraftData(
        DocumentModel $document,
        ?Version $version = null
    ): ?PageSnippetDraftData {
        if (!$version || $document->getModificationDate() < $version->getDate()) {
            return null;
        }

        return new PageSnippetDraftData(
            $version->getId(),
            $version->getDate(),
            $version->isAutoSave()
        );
    }
}

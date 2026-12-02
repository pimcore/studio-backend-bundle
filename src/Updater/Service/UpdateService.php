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

namespace Pimcore\Bundle\StudioBackendBundle\Updater\Service;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueueInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface as DataObjectDataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ViewableLanguagesTrait;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataServiceInterface as DocumentDataService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\CoauthorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Property\Repository\PropertyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementSaveTasks;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder as DataObjectFolder;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Element\DuplicateFullPathException;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use function array_key_exists;
use function in_array;
use function is_bool;
use function sprintf;

/**
 * @internal
 */
final readonly class UpdateService implements UpdateServiceInterface
{
    use ElementProviderTrait;
    use ValidateObjectDataTrait;
    use ViewableLanguagesTrait;

    private const string PUBLISHED_KEY = 'published';

    public function __construct(
        private AdapterLoaderInterface $adapterLoader,
        private DataObjectDataService $objectDataService,
        private DocumentDataService $documentDataService,
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver,
        private ElementIndexServiceInterface $indexService,
        private ElementSaveServiceInterface $elementSaveService,
        private CoauthorServiceInterface $coauthorService,
        private LanguageServiceInterface $languageService,
        private ElementPlacementPermissionServiceInterface $placementPermissionService,
        private OwnerWriteQueueInterface $ownerWriteQueue,
    ) {
    }

    /**
     * @throws ElementSavingFailedException|FieldValidationFailedException|ForbiddenException
     * @throws InvalidArgumentException|NotFoundException
     */
    public function update(string $elementType, int $id, array $data): void
    {
        $user = $this->securityService->getCurrentUser();
        $task = $data[ElementSaveServiceInterface::INDEX_TASK] ?? null;
        $storedElement = $this->getElement($this->serviceResolver, $elementType, $id);
        $this->placementPermissionService->checkPlacementPermissions($storedElement, $data, $user);
        $element = $this->getLatestElement($storedElement, $data, $task);

        $this->checkWritePermissions($element, $user, $task);

        $this->checkPropertiesPermission($element, $user, $data);
        $this->checkPublishedStatePermission($storedElement, $element, $user, $data, $task);

        try {
            $this->applyAndSave($element, $elementType, $id, $data, $user, $task);
        } finally {
            // a refused save leaves the edit's pending owner writes unrun
            if ($element instanceof Concrete) {
                $this->ownerWriteQueue->discard($element);
            }
        }
    }

    /**
     * @throws ElementSavingFailedException|FieldValidationFailedException|ForbiddenException
     */
    private function applyAndSave(
        ElementInterface $element,
        string $elementType,
        int $id,
        array $data,
        UserInterface $user,
        ?string $task
    ): void {
        if (isset($data[self::EDITABLE_DATA_KEY]) && $element instanceof Concrete) {
            $this->objectDataService->updateEditableData(
                $element,
                $data[self::EDITABLE_DATA_KEY],
                $user,
                ElementSaveTasks::appliesRemoteChanges($task)
            );
            unset($data[self::EDITABLE_DATA_KEY]);
        }

        if ($element instanceof Document && !$element instanceof Folder) {
            $this->applyPublishedSetting($element, $data, $user, $task);
            $this->documentDataService->updateDocumentData($element, $data, $user);
            unset($data[DocumentFieldKeys::EDITABLE_DATA->value], $data[DocumentFieldKeys::SETTINGS_DATA->value]);
        }

        foreach ($this->adapterLoader->loadAdapters($elementType) as $adapter) {
            $adapter->update($element, $data);
        }

        $coauthor = $this->coauthorService->extractFromPayload($data);

        try {
            $save = function () use ($element, $user, $task, $data): void {
                $this->elementSaveService->save($element, $user, $task);

                if (isset($data['index'])) {
                    $this->indexService->indexRelatedElements($element, $data['index']);
                }
            };

            $this->coauthorService->runWithCoauthor($coauthor, $save);
        } catch (DuplicateFullPathException) {
            throw new ElementExistsException(
                message: sprintf('Element with full path [%s] already exists', $element->getRealFullPath())
            );
        } catch (ValidationException $e) {
            throw new FieldValidationFailedException(
                $e->getMessage(),
                previous: $e,
                viewableLanguages: $this->getViewableLanguages($this->languageService, $element, $user)
            );
        } catch (ForbiddenException $e) {
            // Publish/unpublish permission is checked inside elementSaveService->save();
            // re-throw so it stays a 403 instead of being masked as a 500 below.
            throw $e;
        } catch (Exception $e) {
            throw new ElementSavingFailedException($id, $e->getMessage());
        }
    }

    /**
     * Persisting object data (save, autoSave, version or an untasked write) requires the workspace
     * `save` permission. Publishing/unpublishing is gated separately by ElementSaveService.
     */
    private function requiresSavePermission(?string $task): bool
    {
        return !in_array(
            $task,
            [ElementSaveTasks::PUBLISH->value, ElementSaveTasks::UNPUBLISH->value],
            true
        );
    }

    /**
     * @throws ForbiddenException
     */
    private function checkWritePermissions(ElementInterface $element, UserInterface $user, ?string $task): void
    {
        if (($element instanceof Concrete || $element instanceof Document) && $this->requiresSavePermission($task)) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::SAVE_PERMISSION);
        }

        if ($element instanceof Asset) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::PUBLISH_PERMISSION);
        }

        // Data object folders have no publish state: every task writes them. View: the folder is returned afterwards.
        if ($element instanceof DataObjectFolder) {
            $this->securityService->hasElementPermissions(
                $element,
                $user,
                [ElementPermissions::VIEW_PERMISSION, ElementPermissions::SAVE_PERMISSION]
            );
        }
    }

    /**
     * The type adapters apply no publish state from the settings data: a changed one needs the publish or unpublish
     * permission. On a plain save the `published` field decides the state, so the settings value is not applied.
     *
     * @throws ForbiddenException
     */
    private function applyPublishedSetting(Document $document, array $data, UserInterface $user, ?string $task): void
    {
        if (ElementSaveTasks::isPlainSave($task) && is_bool($data[self::PUBLISHED_KEY] ?? null)) {
            return;
        }

        $published = $this->getPublishedSetting($document, $data);
        if ($published === null || $published === $document->isPublished()) {
            return;
        }

        $this->securityService->hasElementPermission(
            $document,
            $user,
            $published ? ElementPermissions::PUBLISH_PERMISSION : ElementPermissions::UNPUBLISH_PERMISSION
        );
        $document->setPublished($published);
    }

    /**
     * The `published` value of a document's settings data. A value which is not a boolean counts as not sent.
     */
    private function getPublishedSetting(ElementInterface $element, array $data): ?bool
    {
        if (!$element instanceof Document || $element instanceof Folder) {
            return null;
        }

        $published = $data[DocumentFieldKeys::SETTINGS_DATA->value][self::PUBLISHED_KEY] ?? null;

        return is_bool($published) ? $published : null;
    }

    /**
     * Writing properties requires the workspace `properties` permission, whatever the task.
     *
     * @throws ForbiddenException
     */
    private function checkPropertiesPermission(ElementInterface $element, UserInterface $user, array $data): void
    {
        if (array_key_exists(PropertyRepositoryInterface::INDEX_KEY, $data)) {
            $this->securityService->hasElementPermission($element, $user, ElementPermissions::PROPERTIES_PERMISSION);
        }
    }

    /**
     * A plain save writes the element in the state given by the `published` field, else by the settings data,
     * else by the loaded data, which may be a draft. Changing the live state that way requires the matching
     * workspace permission. It is checked here, before anything of the request is written.
     *
     * @throws ForbiddenException
     */
    private function checkPublishedStatePermission(
        ElementInterface $storedElement,
        ElementInterface $element,
        UserInterface $user,
        array $data,
        ?string $task
    ): void {
        if (
            !ElementSaveTasks::isPlainSave($task)
            || (!$storedElement instanceof Concrete && !$storedElement instanceof Document)
            || (!$element instanceof Concrete && !$element instanceof Document)
        ) {
            return;
        }

        $requested = $data[self::PUBLISHED_KEY] ?? null;
        $published = $requested ?? $this->getPublishedSetting($element, $data) ?? $element->isPublished();
        if ($published === $storedElement->isPublished()) {
            return;
        }

        if ($published === false) {
            $this->securityService->hasElementPermission(
                $storedElement,
                $user,
                ElementPermissions::UNPUBLISH_PERMISSION
            );
        }

        // without the field, the save service stores a published draft as a version if publishing is not permitted
        if ($requested === true) {
            $this->securityService->hasElementPermission($storedElement, $user, ElementPermissions::PUBLISH_PERMISSION);
        }
    }

    private function getLatestElement(
        mixed $element,
        array $data,
        ?string $task
    ): mixed {
        if (($data[self::USE_DRAFT_DATA_KEY] ?? false) !== true) {
            return $element;
        }

        $draftElement = $this->getDraftElement($element);
        if ($element === $draftElement) {
            return $element;
        }

        if ($draftElement instanceof Concrete && $element instanceof Concrete) {
            $this->objectDataService->handleDraftData($draftElement, $element, $task);
        }

        return $draftElement;
    }

    private function getDraftElement(ElementInterface $element): ElementInterface
    {
        if (!$element instanceof Concrete && !$element instanceof PageSnippet) {
            return $element;
        }

        $version = $this->getLatestVersionForUser($element, $this->securityService->getCurrentUser());

        return $this->getVersionData($element, $version);
    }
}

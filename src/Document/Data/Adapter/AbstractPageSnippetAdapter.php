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

namespace Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Model\SettingsDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SettingsNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\AdapterLoader;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Document\StaticPageGenerator;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Document\Snippet;
use Pimcore\Model\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * @internal
 */
#[AutoconfigureTag(AdapterLoader::DOCUMENT_TYPE_ADAPTER_TAG->value)]
abstract readonly class AbstractPageSnippetAdapter implements SetterDataInterface, SettingsNormalizerInterface
{
    private const string PRETTY_URL_KEY = 'prettyUrl';

    private const string PUBLISHED_KEY = 'published';

    private const string CONTENT_MAIN_DOCUMENT_ID_KEY = 'contentMainDocumentId';

    /**
     * Settings data is applied through setters, so only these names reach them.
     * `targetGroupIds` is added by the personalization bundle.
     */
    private const array ALLOWED_SETTINGS_KEYS = [
        'controller',
        'template',
        'staticGeneratorEnabled',
        'staticGeneratorLifetime',
        'targetGroupIds',
    ];

    private const array ALLOWED_PAGE_SETTINGS_KEYS = [
        'title',
        'description',
        self::PRETTY_URL_KEY,
    ];

    private const array ALLOWED_EMAIL_SETTINGS_KEYS = [
        'subject',
        'from',
        'replyTo',
        'to',
        'cc',
        'bcc',
    ];

    public function __construct(
        private SecurityServiceInterface $securityService,
        private StaticPageGenerator $staticPageGenerator
    ) {
    }

    public function setData(Document $document, array $data, UserInterface $user): void
    {
        if (!$document instanceof PageSnippet) {
            return;
        }

        if ($document instanceof Page || $document instanceof Snippet) {
            $this->setMissingEditable($document, $data);
        }

        $this->setSettings($document, $data, $user);
        $this->setEditableData($document, $data);
    }

    abstract public function normalizeSettings(Document $document): ?SettingsDataInterface;

    protected function getBasePageSnippetData(PageSnippet $document): array
    {
        try {
            $url = $document->getUrl();
        } catch (Exception) {
            $url = null;
        }

        $staticLastGenerated = null;
        if ($document->getStaticGeneratorEnabled()) {
            $staticLastGenerated = $this->staticPageGenerator->getLastModified($document);
        }

        return [
            $document->getController(),
            $document->getTemplate(),
            $document->getContentMainDocumentId(),
            $document->getContentMainDocument()?->getRealFullPath(),
            $document->supportsContentMain(),
            $document->getStaticGeneratorEnabled() ?? false,
            $document->getStaticGeneratorLifetime(),
            $staticLastGenerated,
            $url,
        ];
    }

    private function setMissingEditable(Page|Snippet $document, array $data): void
    {
        $document->setMissingRequiredEditable(
            $data[DocumentFieldKeys::MISSING_REQUIRED_EDITABLE->value] ?? false
        );
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function setSettings(PageSnippet $document, array $data, UserInterface $user): void
    {
        if (!isset($data[DocumentFieldKeys::SETTINGS_DATA->value])) {
            return;
        }

        $this->securityService->hasElementPermission($document, $user, ElementPermissions::SETTINGS_PERMISSION);
        $settings = $data[DocumentFieldKeys::SETTINGS_DATA->value];
        if (!is_array($settings)) {
            return;
        }

        if ($document instanceof Page && ($settings[self::PUBLISHED_KEY] ?? false) === true) {
            $document->setMissingRequiredEditable(null);
        }

        $prettyUrl = $settings[self::PRETTY_URL_KEY] ?? null;
        if ($prettyUrl !== null) {
            $settings[self::PRETTY_URL_KEY] = htmlspecialchars($prettyUrl);
        }

        $this->setContentMainDocument($document, $settings, $user);
        $this->setPublished($document, $settings, $user);
        $document->setValues(
            array_intersect_key($settings, array_flip($this->getAllowedSettingsKeys($document)))
        );
    }

    /**
     * @return string[]
     */
    private function getAllowedSettingsKeys(PageSnippet $document): array
    {
        $allowedKeys = self::ALLOWED_SETTINGS_KEYS;
        if ($document instanceof Page) {
            $allowedKeys = [...$allowedKeys, ...self::ALLOWED_PAGE_SETTINGS_KEYS];
        }

        if ($document instanceof Email) {
            $allowedKeys = [...$allowedKeys, ...self::ALLOWED_EMAIL_SETTINGS_KEYS];
        }

        return $allowedKeys;
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function setContentMainDocument(PageSnippet $document, array $settings, UserInterface $user): void
    {
        if (!array_key_exists(self::CONTENT_MAIN_DOCUMENT_ID_KEY, $settings)) {
            return;
        }

        $mainDocumentId = $settings[self::CONTENT_MAIN_DOCUMENT_ID_KEY];
        $currentId = $document->getContentMainDocumentId();
        if ($mainDocumentId === null || $mainDocumentId === '' || $mainDocumentId === 0) {
            if ($currentId === null) {
                return;
            }
            $this->securityService->hasElementPermission($document, $user, ElementPermissions::SAVE_PERMISSION);
            $document->setContentMainDocumentId(null);

            return;
        }

        if (is_numeric($mainDocumentId) && (int) $mainDocumentId === $currentId) {
            return;
        }

        $this->securityService->hasElementPermission($document, $user, ElementPermissions::SAVE_PERMISSION);

        $mainDocument = is_numeric($mainDocumentId)
            ? PageSnippet::getById((int) $mainDocumentId)
            : PageSnippet::getByPath((string) $mainDocumentId);

        if (!$mainDocument instanceof PageSnippet) {
            throw new NotFoundException(ElementTypes::TYPE_DOCUMENT, (string) $mainDocumentId);
        }

        if ($mainDocument->getId() === $currentId) {
            return;
        }

        $this->securityService->hasElementPermission($mainDocument, $user, ElementPermissions::VIEW_PERMISSION);

        try {
            $document->setContentMainDocumentId($mainDocument->getId(), true);
        } catch (Exception $exception) {
            throw new ElementSavingFailedException($document->getId(), $exception->getMessage(), $exception);
        }
    }

    /**
     * @throws ForbiddenException
     */
    private function setPublished(PageSnippet $document, array $settings, UserInterface $user): void
    {
        if (!isset($settings[self::PUBLISHED_KEY])) {
            return;
        }

        $published = (bool) $settings[self::PUBLISHED_KEY];
        if ($published === $document->isPublished()) {
            return;
        }

        $this->securityService->hasElementPermission(
            $document,
            $user,
            $published ? ElementPermissions::PUBLISH_PERMISSION : ElementPermissions::UNPUBLISH_PERMISSION
        );
        $document->setPublished($published);
    }

    private function setEditableData(PageSnippet $document, array $data): void
    {
        if (!isset($data[DocumentFieldKeys::EDITABLE_DATA->value])) {
            return;
        }

        $this->setAppendEditables($document, $data);
        $editableData = $data[DocumentFieldKeys::EDITABLE_DATA->value];
        foreach ($editableData as $name => $value) {
            $document->setRawEditable((string) $name, $value['type'], $value['data'] ?? null);
        }
    }

    private function setAppendEditables(PageSnippet $document, array $data): void
    {
        if (!isset($data[DocumentFieldKeys::APPEND_EDITABLES->value]) ||
            $data[DocumentFieldKeys::APPEND_EDITABLES->value] !== true
        ) {
            $document->setEditables([]);
        }

        $document->getEditables();
    }
}

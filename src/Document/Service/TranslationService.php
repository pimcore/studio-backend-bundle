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

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\Event\PreResponse\TranslationParentEvent;
use Pimcore\Bundle\StudioBackendBundle\Document\Event\PreResponse\TranslationsEvent;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\Translation\TranslationLink;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\Translation\TranslationLinks;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\Translation\TranslationParent;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseErrorKeys;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Service as DocumentService;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function sprintf;

/**
 * @internal
 */
final class TranslationService implements TranslationServiceInterface
{
    use DatabaseErrorTrait;

    private DocumentService $coreDocumentService;

    public function __construct(
        private readonly DocumentServiceInterface $documentService,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SecurityServiceInterface $securityService,
    ) {
        $this->coreDocumentService = new DocumentService();
    }

    /**
     * {@inheritdoc}
     */
    public function getTranslationParent(int $id, string $language): TranslationParent
    {
        $user = $this->securityService->getCurrentUser();
        $document = $this->documentService->getDocumentElement($user, $id);
        $parent = $document->getId() === 1 ? $document : $document->getParent();

        if (!$parent instanceof Document) {
            throw new NotFoundException('parent document for document', $document->getId());
        }

        try {
            $translations = $this->coreDocumentService->getTranslations($parent);
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage(), previous: $this->databaseCause($exception));
        }

        if (!isset($translations[$language])) {
            throw new NotFoundException('translation', $language, 'language');
        }

        $parentElement = $this->documentService->getDocumentElement($user, $translations[$language]);
        $parentTranslation = new TranslationParent($parentElement->getId(), $parentElement->getRealFullPath());
        $this->eventDispatcher->dispatch(
            new TranslationParentEvent($parentTranslation),
            TranslationParentEvent::EVENT_NAME
        );

        return $parentTranslation;
    }

    /**
     * {@inheritdoc}
     */
    public function getDocumentTranslations(int $id): TranslationLinks
    {
        $user = $this->securityService->getCurrentUser();
        $document = $this->documentService->getDocumentElement($user, $id);
        $this->validateDocumentLanguage($document, 'source');

        $translationLinks = [];
        $language = $document->getProperty('language');

        try {
            $links = $this->coreDocumentService->getTranslations($document);
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage(), previous: $this->databaseCause($exception));
        }

        foreach ($links as $linkLanguage => $documentId) {
            // Links to documents the user cannot open are left out; the requested document itself always stays
            if ($documentId !== $document->getId() && !$this->isViewable($user, $documentId)) {
                continue;
            }

            $translationLinks[] = new TranslationLink($linkLanguage, $documentId);
        }

        $translations = new TranslationLinks($language, $translationLinks);
        $this->eventDispatcher->dispatch(
            new TranslationsEvent($translations),
            TranslationsEvent::EVENT_NAME
        );

        return $translations;
    }

    /**
     * {@inheritdoc}
     */
    public function addDocumentTranslation(int $sourceId, int $targetId): void
    {
        $user = $this->securityService->getCurrentUser();
        $source = $this->documentService->getDocumentElement($user, $sourceId);
        $target = $this->documentService->getDocumentElement($user, $targetId);
        $this->validateDocumentLanguage($source, 'source');
        $this->validateDocumentLanguage($target, 'target');

        try {
            $targetTranslationSource = $this->coreDocumentService->getTranslationSourceId($target);
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage(), previous: $this->databaseCause($exception));
        }

        if ($targetTranslationSource !== $target->getId()) {
            throw new InvalidArgumentException($this->getAlreadyLinkedMessage($user, (int)$targetTranslationSource));
        }

        $this->coreDocumentService->addTranslation($source, $target);
    }

    /**
     * {@inheritdoc}
     */
    public function removeDocumentTranslation(int $sourceId, int $targetId): void
    {
        $user = $this->securityService->getCurrentUser();
        $source = $this->documentService->getDocumentElement($user, $sourceId);
        $target = $this->documentService->getDocumentElement($user, $targetId);

        try {
            $this->coreDocumentService->removeTranslationLink($source, $target);
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage(), previous: $this->databaseCause($exception));
        }
    }

    private function getAlreadyLinkedMessage(UserInterface $user, int $sourceId): string
    {
        // The id of a document the user cannot view must not appear in the message
        if (!$this->isViewable($user, $sourceId)) {
            return 'Target Document is already linked to another document. ' .
                'Please unlink the existing relation first.';
        }

        return sprintf(
            'Target Document is already linked to Source Document(ID: %s). ' .
            'Please unlink existing relation first.',
            $sourceId,
        );
    }

    private function isViewable(UserInterface $user, int $documentId): bool
    {
        try {
            $this->documentService->getDocumentElement($user, $documentId);
        } catch (ForbiddenException|NotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function validateDocumentLanguage(Document $document, string $type): void
    {
        if (empty($document->getProperty('language'))) {
            throw new InvalidArgumentException(
                sprintf(
                    '%s Document(ID: %s) has no Language property set.',
                    ucfirst($type),
                    $document->getId(),
                ),
                null,
                HttpResponseErrorKeys::DOCUMENT_LANGUAGE_NOT_SET->value
            );
        }
    }
}

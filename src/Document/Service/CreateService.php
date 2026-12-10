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
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocTypeResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetInitialDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Schema\DocumentAddParameters;
use Pimcore\Bundle\StudioBackendBundle\Document\Util\Trait\DocumentClassTrait;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\Document;
use Pimcore\Model\Document\DocType;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\PageSnippet;
use Pimcore\Model\Document\Service;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Pimcore\Resolver\ResolverInterface;
use function in_array;
use function sprintf;

/**
 * @internal
 */
final readonly class CreateService implements CreateServiceInterface
{
    use DatabaseErrorTrait;
    use DocumentClassTrait;

    public function __construct(
        private DocumentResolverInterface $documentResolver,
        private DocTypeResolverInterface $docTypeResolver,
        private DocumentTypeServiceInterface $documentTypeService,
        private ElementSaveServiceInterface $elementSaveService,
        private ResolverInterface $classResolver,
        private ServiceResolverInterface $serviceResolver,
        private SecurityServiceInterface $securityService,
        private string $defaultController,
        private array $defaultControllers = []
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function createDocument(Document $parent, DocumentAddParameters $parameters, UserInterface $user): int
    {
        $isTranslation = false;
        $baseTranslationDocument = $this->getBaseTranslationDocument($parameters, $user);
        $this->validateInheritanceSource($parameters, $user);
        if ($baseTranslationDocument instanceof Document) {
            $isTranslation = true;
        }

        $data = $this->createData($user, $parameters, $baseTranslationDocument);
        $document = $this->createDocumentElement($data, $parent->getId(), $parameters);

        if ($document instanceof PageSnippet && $parameters->getInheritanceSourceId() !== null) {
            try {
                $document->setContentMainDocumentId($parameters->getInheritanceSourceId());
            } catch (Exception $exception) {
                throw new InvalidArgumentException(
                    sprintf('Could not set main document inheritance source: %s', $exception->getMessage()),
                    $exception
                );
            }
        }

        if ($isTranslation) {
            $this->addLanguageProperty($document, $baseTranslationDocument, $parameters->getLanguage());
        }

        $adapter = $this->documentTypeService->tryTypeAdapter($document->getType());
        if ($adapter instanceof SetInitialDataInterface) {
            $adapter->setInitialData($document, $data, $user);
        }

        try {
            $this->elementSaveService->save($document, $user);
        } catch (Exception $e) {
            // Keeps only a validation refusal or the database error: Symfony may answer by the type of a previous one
            throw new ElementSavingFailedException(
                $document->getId(),
                $e->getMessage(),
                $e instanceof ValidationException ? $e : $this->databaseCause($e)
            );
        }

        // New Document has to be saved already
        if ($isTranslation) {
            $this->addNewTranslation($baseTranslationDocument, $document);
        }

        return $document->getId();
    }

    private function createData(
        UserInterface $user,
        DocumentAddParameters $parameters,
        ?Document $baseTranslationDocument
    ): array {
        $data = $this->addBaseData($user, $parameters);

        return $this->addDocTypeData($data, $parameters, $baseTranslationDocument);
    }

    private function addBaseData(UserInterface $user, DocumentAddParameters $parameters): array
    {
        $baseData = [
            'userOwner' => $user->getId(),
            'published' => false,
            'type' => $parameters->getType(),
            'key' => $this->serviceResolver->getValidKey($parameters->getKey(), ElementTypes::TYPE_DOCUMENT),
        ];

        if ($parameters->getTemplate() !== null) {
            $baseData['template'] = $parameters->getTemplate();
        }

        return $baseData;
    }

    private function addDocTypeData(
        array $data,
        DocumentAddParameters $parameters,
        ?Document $baseTranslationDocument
    ): array {
        $docTypeId = $parameters->getDocTypeId();
        if ($docTypeId !== null) {
            return $this->applyDocTypeData($data, $docTypeId);
        }

        if ($baseTranslationDocument instanceof PageSnippet) {
            return $this->applyBaseDocumentData($data, $baseTranslationDocument);
        }

        if ($this->requiresDefaultController($parameters)) {
            $data['controller'] = $this->getDefaultController($parameters->getType());
        }

        return $data;
    }

    private function applyDocTypeData(array $data, string $docTypeId): array
    {
        $docType = $this->docTypeResolver->getById($docTypeId);
        if (!$docType) {
            return $data;
        }

        return $this->applyBaseDocumentData($data, $docType);
    }

    private function applyBaseDocumentData(array $data, PageSnippet|DocType $document): array
    {
        $data['template'] = $document->getTemplate();
        $data['controller'] = $document->getController();
        $data['staticGeneratorEnabled'] = $document->getStaticGeneratorEnabled();

        return $data;
    }

    private function requiresDefaultController(DocumentAddParameters $parameters): bool
    {
        return in_array($parameters->getType(), DocumentTypes::pageSnippetValues(), true);
    }

    private function getDefaultController(string $type): string
    {
        return $this->defaultControllers[$type] ?? $this->defaultController;
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function getBaseTranslationDocument(DocumentAddParameters $parameters, UserInterface $user): ?Document
    {
        $id = $parameters->getTranslationsSourceId();
        if ($id === null) {
            return null;
        }

        return $this->getViewableDocument($id, $user);
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function validateInheritanceSource(DocumentAddParameters $parameters, UserInterface $user): void
    {
        $id = $parameters->getInheritanceSourceId();
        if ($id === null) {
            return;
        }

        $this->getViewableDocument($id, $user);
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function getViewableDocument(int $id, UserInterface $user): Document
    {
        $document = $this->documentResolver->getById($id);
        if (!$document instanceof Document) {
            throw new NotFoundException(ElementTypes::TYPE_DOCUMENT, $id);
        }

        $this->securityService->hasElementPermission($document, $user, ElementPermissions::VIEW_PERMISSION);

        return $document;
    }

    private function addLanguageProperty(
        Document $document,
        Document $baseTranslationDocument,
        ?string $language
    ): void {
        $properties = $baseTranslationDocument->getProperties();
        $properties = array_merge($properties, $document->getProperties());
        $document->setProperties($properties);
        $document->setProperty('language', 'text', $language, false, true);
    }

    private function addNewTranslation(Document $baseTranslationDocument, Document $document): void
    {
        $service = new Service();
        $service->addTranslation($baseTranslationDocument, $document);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function createDocumentElement(array $data, int $parentId, DocumentAddParameters $parameters): Document
    {
        $documentClass = $this->getClassByType($parameters->getType(), $this->classResolver);
        $document = $this->documentResolver->createByClassName($documentClass, $parentId, $data, false);

        if ($document instanceof Page) {
            $document->setTitle($parameters->getTitle() ?? '');
            $document->setProperty('navigation_name', 'text', $parameters->getNavigationName());
        }

        return $document;
    }
}

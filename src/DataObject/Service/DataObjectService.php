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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service;

use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Enum\Permission\PermissionTypes;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Provider\DataObjectQueryProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DataObjectQuery;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\QueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\DataObjectParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Request\ElementParameters;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\SearchIndexFilterInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\DataObjectDetailEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\DataObjectEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectAddParameters;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectDetail;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\DataObjectPermissions;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Type\DataObjectFolder;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Util\Trait\ValidateObjectDataTrait;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidQueryTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\Service\FilterServiceProviderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\WorkflowPermissionMergerInterface;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementViewPermissionTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\UserPermissionTrait;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowStateServiceInterface;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject as DataObjectModel;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\FactoryInterface;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;
use function sprintf;
use function trim;

/**
 * @internal
 */
final readonly class DataObjectService implements DataObjectServiceInterface
{
    use DatabaseErrorTrait;
    use ElementProviderTrait;
    use ElementViewPermissionTrait;
    use UserPermissionTrait;
    use ValidateObjectDataTrait;

    private const array ALLOWED_TYPES = [
        AbstractObject::OBJECT_TYPE_OBJECT,
        AbstractObject::OBJECT_TYPE_VARIANT,
    ];

    private const string INDEX_SORT = 'index';

    private const int ROOT_ID = 1;

    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private DataServiceInterface $dataService,
        private DataObjectQueryProviderInterface $dataObjectQueryProvider,
        private DataObjectSearchServiceInterface $dataObjectSearchService,
        private DataObjectServiceResolverInterface $dataObjectServiceResolver,
        private FactoryInterface $factory,
        private FilterServiceProviderInterface $filterServiceProvider,
        private EventDispatcherInterface $eventDispatcher,
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver,
        private ElementSaveServiceInterface $elementSaveService,
        private WorkflowPermissionMergerInterface $workflowPermissionMerger,
        private WorkflowStateServiceInterface $workflowStateService,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function addDataObject(
        int $parentId,
        DataObjectAddParameters $parameters,
    ): int {
        $user = $this->securityService->getCurrentUser();
        $parent = $this->getValidParent($user, $parentId);
        $class = $this->getValidClass($this->classDefinitionResolver, $parameters->getClassId());
        if (!$user->isAllowed($class->getId(), 'class')) {
            throw new ForbiddenException(sprintf('Missing permission to use class %s', $class->getName()));
        }

        $fullPath = $this->getElementFullPath($parent->getFullPath(), $parameters->getKey());
        if ($this->dataObjectServiceResolver->pathExists($fullPath)) {
            throw new ElementExistsException(error: $fullPath);
        }

        $object =$this->getValidObjectByClass($parameters->getType(), $class->getName());

        return $this->createNewObject(
            $parent->getId(),
            $object,
            $class,
            $user,
            $parameters
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getDataObjects(DataObjectParameters $parameters): Collection
    {
        /** @var SearchIndexFilterInterface $filterService */
        $filterService = $this->filterServiceProvider->create(SearchIndexFilterInterface::SERVICE_TYPE);

        $query = $this->dataObjectQueryProvider->createDataObjectQuery();
        $user = $this->securityService->getCurrentUser();
        // The user has to be set before filtering, filters apply the user's permissions.
        $query->setUser($user);
        $query = $filterService->applyFilters(
            $query,
            $parameters,
            ElementTypes::TYPE_DATA_OBJECT
        );

        $parentId = $parameters->getParentId() ?? self::ROOT_ID;
        $parent = $this->getElement($this->serviceResolver, ElementTypes::TYPE_OBJECT, $parentId);
        if (!$parent instanceof DataObjectModel) {
            throw new NotFoundException(ElementTypes::TYPE_OBJECT, $parentId);
        }

        // A parent the user may not list is answered like a missing one. The check is list, not view: the folders
        // above a user's workspace are only listable. The root always exists, the search limits what it returns.
        /** @var User $user */
        if ($parentId !== self::ROOT_ID && !$parent->isAllowed(ElementPermissions::LIST_PERMISSION, $user)) {
            throw new NotFoundException(ElementTypes::TYPE_OBJECT, $parentId);
        }

        $this->setTreeSorting($parent, $query, $parameters->getPathIncludeParent());
        $this->addVariantsQuery($parent, $query, $parameters->getPathIncludeDescendants());
        $result = $this->dataObjectSearchService->searchDataObjects(
            $query,
            $this->getTreePermissionType($parameters)
        );
        $items = $result->getItems();

        $this->workflowStateService->applyVisibleStates($items, ElementTypes::TYPE_DATA_OBJECT);

        foreach ($items as $item) {
            $this->dispatchTreeEvent($item);
        }

        return new Collection($result->getTotalItems(), $items);
    }

    /**
     * {@inheritdoc}
     */
    public function getDataObject(int $id, bool $getDetailData = true): DataObjectDetail|DataObjectFolder
    {
        $user = $this->securityService->getCurrentUser();
        $this->assertElementViewPermission(ElementTypes::TYPE_OBJECT, $id, $user);
        $dataObject = $this->dataObjectSearchService->getDataObjectById($id, $user);

        $this->applyWorkflowPermissions($dataObject);

        if ($getDetailData) {
            $this->getObjectDetailData($dataObject);
        }

        $this->dispatchDetailEvent($dataObject);

        return $dataObject;
    }

    /**
     * {@inheritdoc}
     */
    public function getDataObjectForUser(int $id, UserInterface $user): DataObjectDetail|DataObjectFolder
    {
        $this->assertElementViewPermission(ElementTypes::TYPE_OBJECT, $id, $user);
        $dataObject = $this->dataObjectSearchService->getDataObjectById($id, $user);

        // the workflow place conditions are evaluated for the current request user only: for any other user
        // the permissions stay the workspace permissions instead of mixing two user contexts
        if ($this->isCurrentUser($user)) {
            $this->applyWorkflowPermissions($dataObject);
        }

        $this->dispatchDetailEvent($dataObject);

        return $dataObject;
    }

    /**
     * {@inheritdoc}
     */
    public function getDataObjectElement(
        UserInterface $user,
        int $dataObjectId,
    ): DataObjectModel {
        $dataObject = $this->getElement($this->serviceResolver, ElementTypes::TYPE_OBJECT, $dataObjectId);
        $this->securityService->hasElementPermission($dataObject, $user, ElementPermissions::VIEW_PERMISSION);

        if (!$dataObject instanceof DataObjectModel) {
            throw new InvalidElementTypeException($dataObject->getType());
        }

        return $dataObject;
    }

    /**
     * {@inheritdoc}
     */
    public function getDataObjectElementByPath(
        UserInterface $user,
        string $path,
    ): DataObjectModel {
        $dataObject = $this->getElementByPath($this->serviceResolver, ElementTypes::TYPE_OBJECT, $path);
        $this->securityService->hasElementPermission($dataObject, $user, ElementPermissions::VIEW_PERMISSION);

        if (!$dataObject instanceof DataObjectModel) {
            throw new InvalidElementTypeException($dataObject->getType());
        }

        return $dataObject;
    }

    /**
     * {@inheritdoc}
     */
    public function setTreeSorting(DataObjectModel $parent, QueryInterface $dataObjectQuery, bool $includeParent): void
    {
        if (!$dataObjectQuery instanceof DataObjectQuery) {
            throw new InvalidQueryTypeException(
                HttpResponseCodes::BAD_REQUEST->value,
                'Query type has to be instance of ' . DataObjectQuery::class
            );
        }

        if ($includeParent === false && $parent->getChildrenSortBy() === self::INDEX_SORT) {
            $dataObjectQuery->orderByIndex();

            return;
        }

        $dataObjectQuery->orderByPath(strtolower($parent->getChildrenSortOrder()));
    }

    private function addVariantsQuery(
        DataObjectModel $parent,
        QueryInterface $dataObjectQuery,
        bool $includeDescendants
    ): void {
        if ($includeDescendants === true || !$parent instanceof Concrete) {
            return;
        }

        if (!$dataObjectQuery instanceof DataObjectQuery) {
            throw new InvalidQueryTypeException(
                HttpResponseCodes::BAD_REQUEST->value,
                'Query type has to be instance of ' . DataObjectQuery::class
            );
        }

        try {
            $class = $parent->getClass();
            if ($class->getAllowVariants() === false || $class->getShowVariants() === true) {
                return;
            }

            $dataObjectQuery->excludeVariants();
        } catch (Exception $e) {
            throw new NotFoundException('class', $parent->getId(), 'object with ID', $e);
        }
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function getValidParent(UserInterface $user, int $parentId): DataObjectModel
    {
        $parent = $this->getDataObjectElement($user, $parentId);
        $this->securityService->hasElementPermission($parent, $user, ElementPermissions::CREATE_PERMISSION);

        return $parent;
    }

    /**
     * @throws DatabaseException|InvalidElementTypeException
     */
    private function getValidObjectByClass(string $objectType, string $className): Concrete
    {
        if (!in_array($objectType, self::ALLOWED_TYPES, true)) {
            throw new InvalidElementTypeException($objectType);
        }

        // class needs to be an upper case for factory
        $className = ucfirst($className);
        $object = $this->factory->build('Pimcore\\Model\\DataObject\\' . $className);
        if (!$object instanceof Concrete) {
            throw new DatabaseException(sprintf('Class %s is not a valid data object class', $className));
        }

        return $object;
    }

    /**
     * @throws ElementSavingFailedException
     */
    private function createNewObject(
        int $parentId,
        Concrete $object,
        ClassDefinition $class,
        UserInterface $user,
        DataObjectAddParameters $parameters,
    ): int {
        try {
            $object->setClassId($class->getId());
            $object->setClassName($class->getName());
            $object->setParentId($parentId);
            $object->setKey($parameters->getKey());
            $object->setType($parameters->getType());
            $object->setCreationDate(time());
            $object->setUserOwner($user->getId());
            $object->setPublished(false);

            $this->elementSaveService->save($object, $user, null);

            return $object->getId();
        } catch (Exception $exception) {
            // Keeps only a validation refusal or the database error: Symfony may answer by the type of a previous one
            throw new ElementSavingFailedException(
                null,
                $exception->getMessage(),
                $exception instanceof ValidationException ? $exception : $this->databaseCause($exception)
            );
        }
    }

    /**
     * @throws InvalidElementTypeException|NotFoundException
     */
    private function getObjectDetailData(DataObjectFolder|DataObjectDetail $dataObject): void
    {
        $element = $this->getElement($this->serviceResolver, ElementTypes::TYPE_OBJECT, $dataObject->getId());
        $version = $this->getLatestVersionForUser($element, $this->securityService->getCurrentUser());
        $element = $this->getVersionData($element, $version);

        if (!$element instanceof DataObjectModel) {
            return;
        }

        $this->dataService->setObjectDetailData(
            $dataObject,
            $element,
            $version
        );
    }

    /**
     * The permissions of the search index only know the user's workspace permissions. Restrict them by the
     * current workflow place so that the response matches what the save/publish endpoints enforce.
     * The stored element is evaluated, not a version/draft of it, as the workflow state lives on the element.
     */
    private function applyWorkflowPermissions(DataObjectFolder|DataObjectDetail $dataObject): void
    {
        if (!$dataObject->getHasWorkflowWithPermissions()) {
            return;
        }

        $element = $this->getElement($this->serviceResolver, ElementTypes::TYPE_OBJECT, $dataObject->getId());
        $permissions = $this->workflowPermissionMerger->mergeWorkflowPermissions(
            $dataObject->getPermissions(),
            $element
        );

        if ($permissions instanceof DataObjectPermissions) {
            $dataObject->setPermissions($permissions);
        }
    }

    private function isCurrentUser(UserInterface $user): bool
    {
        return $this->securityService->isLoggedIn()
            && $this->securityService->getCurrentUser()->getId() === $user->getId();
    }

    private function dispatchTreeEvent(mixed $dataObject): void
    {
        $this->eventDispatcher->dispatch(
            new DataObjectEvent($dataObject),
            DataObjectEvent::EVENT_NAME
        );
    }

    private function dispatchDetailEvent(DataObjectDetail|DataObjectFolder $dataObject): void
    {
        $this->eventDispatcher->dispatch(
            new DataObjectDetailEvent($dataObject),
            DataObjectDetailEvent::EVENT_NAME
        );
    }

    /**
     * Tree searches with a PQL filter use the view permission, all others the list permission.
     */
    private function getTreePermissionType(ElementParameters $parameters): PermissionTypes
    {
        $pqlQuery = $parameters->getPqlQuery();
        if ($pqlQuery !== null && trim($pqlQuery) !== '') {
            return PermissionTypes::VIEW;
        }

        return PermissionTypes::LIST;
    }
}

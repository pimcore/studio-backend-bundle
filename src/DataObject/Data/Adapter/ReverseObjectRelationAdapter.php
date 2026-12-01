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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\RemoteStorageDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\OwnerWriteQueueInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Link;
use Pimcore\Model\DataObject\ClassDefinition\Data\Relations\AbstractRelations;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Helper\UnloadedRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\PreGetValueHookInterface;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use function array_filter;
use function array_key_exists;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function is_array;
use function method_exists;
use function spl_object_id;
use function sprintf;
use function ucfirst;

/**
 * @internal
 */
#[AutoconfigureTag(DataAdapterLoaderInterface::ADAPTER_TAG)]
final readonly class ReverseObjectRelationAdapter implements
    SetterDataInterface,
    DataNormalizerInterface,
    RemoteStorageDataInterface
{
    public function __construct(
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        private DataObjectServiceResolverInterface $dataObjectServiceResolver,
        private LoggerInterface $pimcoreLogger,
        private RelationDataServiceInterface $relationDataService,
        private SecurityServiceInterface $securityService,
        private OwnerWriteQueueInterface $ownerWriteQueue,
        private EventDispatcherInterface $eventDispatcher
    ) {
    }

    /**
     * @throws Exception
     */
    public function getDataForSetter(
        Concrete $element,
        Data $fieldDefinition,
        string $key,
        array $data,
        UserInterface $user,
        ?FieldContextData $contextData = null,
        bool $isPatch = false
    ): null {
        if (!$fieldDefinition instanceof ReverseObjectRelation) {
            return null;
        }

        $relationData = $this->relationDataService->getSetterData(
            $element,
            $fieldDefinition,
            $this,
            $isPatch,
            $data[$key],
            $contextData
        );
        $remoteClass = $this->classDefinitionResolver->getByName($fieldDefinition->getOwnerClassName());
        if ($remoteClass === null || $relationData === null) {
            return null;
        }

        $ownerFieldName = $fieldDefinition->getOwnerFieldName();
        $relations = $element->getRelationData($ownerFieldName, false, $remoteClass->getId());
        $this->processRemoteOwnerRelations(
            $element,
            $relations,
            $relationData,
            $ownerFieldName,
            $fieldDefinition->getOwnerClassName(),
            $user
        );

        return null;
    }

    /**
     * @return RelatedElementData[]|null
     */
    public function normalize(
        mixed $value,
        Data $fieldDefinition
    ): ?array {
        if (!is_array($value)) {
            return null;
        }

        return $this->relationDataService->getRelationElementsData($value);
    }

    private function processRemoteOwnerRelations(
        Concrete $element,
        array $relations,
        array $newRelations,
        string $ownerFieldName,
        string $ownerClassName,
        UserInterface $user
    ): void {
        $getter = 'get' . ucfirst($ownerFieldName);
        $setter = 'set' . ucfirst($ownerFieldName);
        $dataToProcess = $this->getRemoteOwnerRelations($relations, $newRelations);
        // Resolve every removal, then validate all of them against the planned values, and only then
        // write, so that a rejected removal leaves no owner changed. An owner with repeated assignments
        // is listed once per assignment; it is processed once and loses every occurrence of the element.
        [$removals, $plannedValues] = $this->resolveRemovals(
            array_unique(array_diff($dataToProcess['originals'], $dataToProcess['changed'])),
            $element,
            $getter,
            $ownerClassName,
            $user
        );

        foreach ($removals as [$remoteObject, $removal]) {
            if ($removal !== null) {
                $this->assertRemovalAllowed(
                    $remoteObject,
                    $element,
                    $getter,
                    $ownerFieldName,
                    $removal['value'],
                    $plannedValues
                );
            }
        }

        // Owners to add are checked before the first write too, so a refused owner leaves every owner unchanged.
        $additions = $this->resolveAdditions(
            array_diff($dataToProcess['changed'], $dataToProcess['originals']),
            $ownerClassName,
            $user
        );
        foreach ($removals as [$remoteObject, $removal]) {
            $this->assertOwnerSaveAllowed($remoteObject, $element, $ownerFieldName, 'remove', $removal);
        }
        foreach ($additions as $remoteObject) {
            $this->assertOwnerSaveAllowed(
                $remoteObject,
                $element,
                $ownerFieldName,
                'add',
                ['value' => $this->getValueWithAddition($remoteObject, $element, $getter, $ownerFieldName)]
            );
        }

        // The edited object's own save can still be refused, so the owners are written only once it succeeded.
        $this->ownerWriteQueue->defer(
            $element,
            function () use ($removals, $additions, $element, $getter, $setter, $ownerFieldName, $user): void {
                foreach ($removals as [$remoteObject, $removal]) {
                    if ($removal !== null) {
                        $remoteObject->$setter($removal['value']);
                    }
                    $this->saveRemoteObject($remoteObject, $element, 'deleted', $ownerFieldName, $user);
                }

                foreach ($additions as $remoteObject) {
                    $this->handleAddCurrentData($remoteObject, $element, $getter, $setter, $ownerFieldName, $user);
                }
            }
        );
    }

    /**
     * @param array<int, int|string> $ids
     *
     * @return array{0: array<int, array{0: Concrete, 1: array{value: mixed}|null}>, 1: array<int, mixed>}
     *         the removals and the post-removal value of every owner that changes, by id
     *
     * @throws ForbiddenException|ValidationException
     */
    private function resolveRemovals(
        array $ids,
        Concrete $element,
        string $getter,
        string $ownerClassName,
        UserInterface $user
    ): array {
        $removals = [];
        $plannedValues = [];
        foreach ($ids as $id) {
            $remoteObject = $this->concreteObjectResolver->getById($id);
            if ($remoteObject === null) {
                continue;
            }

            $this->assertOwnerAccessible($remoteObject, $ownerClassName, $user);
            $removal = $this->resolveRemoval($remoteObject, $element, $getter);
            $removals[] = [$remoteObject, $removal];
            if ($removal !== null) {
                $plannedValues[$remoteObject->getId()] = $removal['value'];
            }
        }

        return [$removals, $plannedValues];
    }

    /**
     * @param array<int, int|string> $ids
     *
     * @return Concrete[]
     *
     * @throws ForbiddenException|ValidationException
     */
    private function resolveAdditions(array $ids, string $ownerClassName, UserInterface $user): array
    {
        $additions = [];
        foreach ($ids as $id) {
            $remoteObject = $this->concreteObjectResolver->getById($id);
            if ($remoteObject === null) {
                continue;
            }

            $this->assertOwnerAccessible($remoteObject, $ownerClassName, $user);
            $additions[] = $remoteObject;
        }

        return $additions;
    }

    /**
     * The owner is written on behalf of the given user, so it has to be an object of the owner class and the
     * user needs the save permission on it, plus the publish permission when the owner is published.
     *
     * @throws ForbiddenException|ValidationException
     */
    private function assertOwnerAccessible(Concrete $remoteObject, string $ownerClassName, UserInterface $user): void
    {
        if ($remoteObject->getClassName() !== $ownerClassName) {
            throw new ValidationException(
                sprintf(
                    'Object [ %d ] is not an object of the owner class [ %s ]',
                    $remoteObject->getId(),
                    $ownerClassName
                )
            );
        }

        $this->securityService->hasElementPermission($remoteObject, $user, ElementPermissions::SAVE_PERMISSION);
        if ($remoteObject->isPublished()) {
            $this->securityService->hasElementPermission(
                $remoteObject,
                $user,
                ElementPermissions::PUBLISH_PERMISSION
            );
        }
    }

    private function getRemoteOwnerRelations(array $relations, array $newRelations): array
    {
        $originals = [];
        $changed = [];
        foreach ($relations as $relation) {
            $originals[] = $relation['dest_id'];
        }
        foreach ($newRelations as $newRelation) {
            $changed[] = $newRelation['id'];
        }

        return [
            'originals' => $originals,
            'changed' => $changed,
        ];
    }

    /**
     * Returns the owner's relation value after removing the element, or null when the owner does not
     * hold the element and nothing has to change. Entries are matched by element type and id, so an
     * asset or document sharing the numeric id stays, and retained entries keep their metadata wrapper.
     *
     * @return array{value: mixed}|null
     */
    private function resolveRemoval(Concrete $remoteObject, Concrete $element, string $getter): ?array
    {
        $currentData = method_exists($remoteObject, $getter) ? $remoteObject->$getter() : null;
        if ($currentData === null) {
            return null;
        }

        if (!is_array($currentData)) {
            return $this->isRelationToElement($currentData, $element) ? ['value' => null] : null;
        }

        $remainingData = array_values(array_filter(
            $currentData,
            fn (mixed $relation): bool => !$this->isRelationToElement($relation, $element)
        ));
        if (count($remainingData) === count($currentData)) {
            return null;
        }

        return ['value' => $remainingData];
    }

    private function isRelationToElement(mixed $relation, Concrete $element): bool
    {
        return match (true) {
            $relation instanceof ObjectMetadata => $relation->getObjectId() === $element->getId(),
            $relation instanceof ElementMetadata => $relation->getElementType() === ElementTypes::TYPE_OBJECT
                && $relation->getElementId() === $element->getId(),
            default => $relation instanceof AbstractObject && $relation->getId() === $element->getId(),
        };
    }

    /**
     * The owner is saved with its forward relation cleared; if that field is mandatory the save
     * would fail validation, so refuse the removal up front with a message that names the cause.
     *
     * @param array<int, mixed>|null $remainingData the owner's relation data after the removal,
     *                                              null for a cleared single relation
     * @param array<int, mixed> $plannedValues the post-removal values of every owner in this edit, by id
     *
     * @throws ValidationException
     */
    private function assertRemovalAllowed(
        Concrete $remoteObject,
        Concrete $element,
        string $getter,
        string $ownerFieldName,
        ?array $remainingData,
        array $plannedValues
    ): void {
        if ($remoteObject->getOmitMandatoryCheck()) {
            // Core skips the mandatory check for this owner (e.g. it is unpublished), so does the removal.
            return;
        }

        $ownerFieldDefinition = $remoteObject->getClass()->getFieldDefinition($ownerFieldName);
        if (
            $ownerFieldDefinition === null
            || !$ownerFieldDefinition->getMandatory()
            || !$ownerFieldDefinition->isEmpty($remainingData)
            || $this->hasInheritedValue($remoteObject, $ownerFieldDefinition, $getter, $plannedValues)
        ) {
            return;
        }

        throw new ValidationException(
            sprintf(
                'Cannot remove the relation to object [ %d ] from the reverse side:'
                . ' field [ %s ] of the owner object [ %d ] is mandatory',
                $element->getId(),
                $ownerFieldName,
                $remoteObject->getId()
            )
        );
    }

    /**
     * Mirrors core validation, which accepts an empty inheritable field when an ancestor provides a
     * value. Ancestors that lose their value in the same edit count with their planned value.
     *
     * @param array<int, mixed> $plannedValues
     */
    private function hasInheritedValue(
        Concrete $remoteObject,
        Data $ownerFieldDefinition,
        string $getter,
        array $plannedValues
    ): bool {
        if (!$remoteObject->getClass()->getAllowInherit() || !$ownerFieldDefinition->supportsInheritance()) {
            return false;
        }

        $parent = $remoteObject->getNextParentForInheritance();
        while ($parent !== null) {
            if (array_key_exists($parent->getId(), $plannedValues)) {
                $value = $plannedValues[$parent->getId()];
            } elseif (method_exists($parent, $getter)) {
                $value = $this->dataObjectServiceResolver->useInheritedValues(
                    false,
                    static fn (): mixed => $parent->$getter()
                );
            } else {
                return false;
            }

            if (!$ownerFieldDefinition->isEmpty($value)) {
                return true;
            }

            $parent = $parent->getNextParentForInheritance();
        }

        return false;
    }

    /**
     * The owners are saved only after the edited object, so the validation core runs on an owner's save runs
     * here, while the edit can still be refused. The owner field itself is checked only for an addition (its
     * planned value, never empty): a removal only drops entries, and its mandatory check is assertRemovalAllowed's.
     * As on save, PRE_UPDATE_VALIDATION_EXCEPTION listeners judge the refusals, with the owner field holding its
     * planned value.
     *
     * @param array{value: mixed}|null $planned the owner field's value after the edit, null when it stays
     *
     * @throws ValidationException
     */
    private function assertOwnerSaveAllowed(
        Concrete $remoteObject,
        Concrete $element,
        string $ownerFieldName,
        string $action,
        ?array $planned
    ): void {
        $omitMandatoryCheck = $remoteObject->getOmitMandatoryCheck();
        $refusals = [];
        $fieldOf = [];
        foreach ($remoteObject->getClass()->getFieldDefinitions() as $fieldDefinition) {
            $fieldName = $fieldDefinition->getName();

            try {
                if ($fieldName === $ownerFieldName) {
                    if ($action === 'add' && $planned !== null) {
                        $fieldDefinition->checkValidity($planned['value'], true);
                    }

                    continue;
                }

                $this->assertFieldValid($remoteObject, $fieldDefinition, $omitMandatoryCheck);
            } catch (ValidationException $e) {
                $refusals[] = $e;
                $fieldOf[spl_object_id($e)] = $fieldName;
            }
        }

        $event = new DataObjectEvent($remoteObject, [
            'validationExceptions' => $refusals,
            'message' => 'Validation failed: ',
            'separator' => ' / ',
        ]);
        $this->withPlannedOwnerValue(
            $remoteObject,
            $ownerFieldName,
            $planned,
            fn () => $this->eventDispatcher->dispatch($event, DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION)
        );

        $messages = [];
        $first = null;
        foreach ($event->getArgument('validationExceptions') ?? [] as $refusal) {
            if (!$refusal instanceof ValidationException) {
                continue;
            }
            $first ??= $refusal;
            // a refusal a listener added belongs to no field
            $fieldName = $fieldOf[spl_object_id($refusal)] ?? null;
            $messages[] = sprintf(
                '%sthe owner object [ %d ] refuses its save: %s',
                $fieldName === null ? '' : sprintf('field [ %s ] of ', $fieldName),
                $remoteObject->getId(),
                $refusal->getMessage()
            );
        }

        if ($first !== null) {
            throw new ValidationException(
                sprintf(
                    'Cannot %s the relation to object [ %d ] from the reverse side: %s',
                    $action,
                    $element->getId(),
                    implode(' / ', $messages)
                ),
                previous: $first
            );
        }
    }

    /**
     * Runs $fn while the owner field holds its planned value, the value it has when core's save dispatches the
     * event, and restores the owner's own value after: the owner is written only once the edited object is saved.
     *
     * @param array{value: mixed}|null $planned
     */
    private function withPlannedOwnerValue(
        Concrete $remoteObject,
        string $ownerFieldName,
        ?array $planned,
        callable $fn
    ): void {
        $getter = 'get' . ucfirst($ownerFieldName);
        $setter = 'set' . ucfirst($ownerFieldName);
        if ($planned === null || !method_exists($remoteObject, $getter) || !method_exists($remoteObject, $setter)) {
            $fn();

            return;
        }

        // with inheritance the getter may return a parent's value, which is not the owner's own
        $ownValue = $remoteObject->getClass()->getAllowInherit()
            ? $this->dataObjectServiceResolver->useInheritedValues(
                false,
                static fn (): mixed => $remoteObject->$getter()
            )
            : $remoteObject->$getter();
        $remoteObject->$setter($planned['value']);

        try {
            $fn();
        } finally {
            $remoteObject->$setter($ownValue);
        }
    }

    /**
     * Mirrors the check of one field in core's Concrete::update.
     *
     * @throws ValidationException
     */
    private function assertFieldValid(Concrete $remoteObject, Data $fieldDefinition, bool $omitMandatoryCheck): void
    {
        if (
            $fieldDefinition instanceof CalculatedValue
            || ($fieldDefinition instanceof ReverseObjectRelation
                && (!$fieldDefinition->getMandatory() || $omitMandatoryCheck))
            || $this->isValidUnloadedRelation($remoteObject, $fieldDefinition, $omitMandatoryCheck)
        ) {
            return;
        }

        $getter = 'get' . ucfirst($fieldDefinition->getName());
        if (!method_exists($remoteObject, $getter)) {
            return;
        }

        $params = $fieldDefinition instanceof Link ? ['resetInvalidFields' => true] : [];
        $value = $remoteObject->$getter();

        try {
            $fieldDefinition->checkValidity($value, $omitMandatoryCheck, $params);
        } catch (ValidationException $e) {
            if (
                !$remoteObject->getClass()->getAllowInherit()
                || !$fieldDefinition->supportsInheritance()
                || !$fieldDefinition->isEmpty($value)
            ) {
                throw $e;
            }

            $this->dataObjectServiceResolver->useInheritedValues(
                true,
                static fn () => $fieldDefinition->checkValidity($remoteObject->$getter(), $omitMandatoryCheck, $params)
            );
        }
    }

    /**
     * As core's save: a lazy loaded relation not read in this request is judged by its stored rows instead of
     * loading every related element. A pre get value hook may replace the stored value, so it is loaded then.
     */
    private function isValidUnloadedRelation(
        Concrete $remoteObject,
        Data $fieldDefinition,
        bool $omitMandatoryCheck
    ): bool {
        return $fieldDefinition instanceof AbstractRelations
            && !$remoteObject instanceof PreGetValueHookInterface
            && !$remoteObject->isLazyKeyLoaded($fieldDefinition->getName())
            && UnloadedRelation::isValid(
                $fieldDefinition,
                $remoteObject,
                [],
                $fieldDefinition->getMandatory() && !$omitMandatoryCheck,
                $this->concreteObjectResolver->doGetInheritedValues($remoteObject),
                false
            );
    }

    private function getValueWithAddition(
        Concrete $remoteObject,
        Concrete $element,
        string $getter,
        string $ownerFieldName
    ): mixed {
        $currentData = method_exists($remoteObject, $getter) ? $remoteObject->$getter() : null;
        $newEntry = $this->createOwnerEntry($remoteObject, $element, $ownerFieldName);
        if (!is_array($currentData)) {
            return $newEntry;
        }
        $currentData[] = $newEntry;

        return $currentData;
    }

    private function handleAddCurrentData(
        Concrete $remoteObject,
        Concrete $element,
        string $getter,
        string $setter,
        string $ownerFieldName,
        UserInterface $user
    ): void {
        $remoteObject->$setter($this->getValueWithAddition($remoteObject, $element, $getter, $ownerFieldName));

        $this->saveRemoteObject($remoteObject, $element, 'added', $ownerFieldName, $user);
    }

    /**
     * Advanced many-to-many owner fields only accept metadata wrappers around their targets, any other
     * owner field stores the object itself.
     */
    private function createOwnerEntry(
        Concrete $remoteObject,
        Concrete $element,
        string $ownerFieldName
    ): Concrete|ObjectMetadata|ElementMetadata {
        $ownerFieldDefinition = $remoteObject->getClass()->getFieldDefinition($ownerFieldName);

        return match (true) {
            $ownerFieldDefinition instanceof AdvancedManyToManyObjectRelation => new ObjectMetadata(
                $ownerFieldName,
                $ownerFieldDefinition->getColumnKeys(),
                $element
            ),
            $ownerFieldDefinition instanceof AdvancedManyToManyRelation => new ElementMetadata(
                $ownerFieldName,
                $ownerFieldDefinition->getColumnKeys(),
                $element
            ),
            default => $element,
        };
    }

    /**
     * Runs after the edited object's save was committed, with the owner's validation already run up front: what
     * still fails here (a listener refusing the save, the database) is logged and the other owners are still
     * written, as refusing the request now would report a save that already happened as refused.
     */
    private function saveRemoteObject(
        Concrete $remoteObject,
        Concrete $element,
        string $action,
        string $fieldName,
        UserInterface $user
    ): void {
        try {
            $actionTarget = 'to';
            if ($action === 'deleted') {
                $actionTarget = 'from';
            }
            $remoteObject->setUserModification($user->getId());
            $remoteObject->save();
            $this->pimcoreLogger->debug(
                sprintf(
                    'Saved object id [ %d ] by remote modification through [ %d ], Action: %s [ %d ] %s [ %s ]',
                    $remoteObject->getId(),
                    $element->getId(),
                    $action,
                    $element->getId(),
                    $actionTarget,
                    $fieldName
                )
            );
        } catch (Exception $e) {
            $this->pimcoreLogger->error(
                sprintf(
                    'Failed to save object id [ %d ] by remote modification through [ %d ]',
                    $remoteObject->getId(),
                    $element->getId()
                ),
                ['exception' => $e]
            );
        }
    }
}

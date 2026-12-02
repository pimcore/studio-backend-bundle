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

namespace Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data;

use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Event\DataObjectEvents;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\CalculatedValue;
use Pimcore\Model\DataObject\ClassDefinition\Data\Link;
use Pimcore\Model\DataObject\ClassDefinition\Data\Relations\AbstractRelations;
use Pimcore\Model\DataObject\ClassDefinition\Data\ReverseObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Helper\UnloadedRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\PreGetValueHookInterface;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use function array_key_exists;
use function implode;
use function method_exists;
use function spl_object_id;
use function sprintf;
use function ucfirst;

/**
 * @internal
 */
final readonly class OwnerSaveValidator implements OwnerSaveValidatorInterface
{
    public function __construct(
        private ConcreteObjectResolverInterface $concreteObjectResolver,
        private DataObjectServiceResolverInterface $dataObjectServiceResolver,
        private EventDispatcherInterface $eventDispatcher,
        private PimcoreResolverInterface $pimcoreResolver,
        private SecurityServiceInterface $securityService
    ) {
    }

    public function assertOwnerWritable(Concrete $owner, string $ownerClassName, UserInterface $user): void
    {
        if ($owner->getClassName() !== $ownerClassName) {
            throw new ValidationException(
                sprintf(
                    'Object [ %d ] is not an object of the owner class [ %s ]',
                    $owner->getId(),
                    $ownerClassName
                )
            );
        }

        $this->securityService->hasElementPermission($owner, $user, ElementPermissions::SAVE_PERMISSION);
        if ($owner->isPublished()) {
            $this->securityService->hasElementPermission($owner, $user, ElementPermissions::PUBLISH_PERMISSION);
        }
    }

    /**
     * The owner is saved with its forward relation cleared; if that field is mandatory the save would fail
     * validation, so the removal is refused up front with a message that names the cause.
     */
    public function assertRemovalAllowed(
        Concrete $owner,
        Concrete $element,
        string $ownerFieldName,
        ?array $remainingData,
        array $plannedValues
    ): void {
        if ($owner->getOmitMandatoryCheck()) {
            // Core skips the mandatory check for this owner (e.g. it is unpublished), so does the removal.
            return;
        }

        $ownerFieldDefinition = $owner->getClass()->getFieldDefinition($ownerFieldName);
        if (
            $ownerFieldDefinition === null
            || !$ownerFieldDefinition->getMandatory()
            || !$ownerFieldDefinition->isEmpty($remainingData)
            || $this->hasInheritedValue(
                $owner,
                $ownerFieldDefinition,
                'get' . ucfirst($ownerFieldName),
                $plannedValues
            )
        ) {
            return;
        }

        throw new ValidationException(
            sprintf(
                'Cannot remove the relation to object [ %d ] from the reverse side:'
                . ' field [ %s ] of the owner object [ %d ] is mandatory',
                $element->getId(),
                $ownerFieldName,
                $owner->getId()
            )
        );
    }

    /**
     * The owner field itself is checked only for an addition (its planned value, never empty): a removal only
     * drops entries, and its mandatory check is the caller's. As on save, the other fields are checked and
     * PRE_UPDATE_VALIDATION_EXCEPTION listeners judge the refusals with the owner field holding its planned value.
     */
    public function assertSaveAllowed(
        Concrete $owner,
        Concrete $element,
        string $ownerFieldName,
        string $action,
        ?array $planned
    ): void {
        $event = new DataObjectEvent($owner, [
            'message' => 'Validation failed: ',
            'separator' => ' / ',
        ]);
        $fieldOf = $this->withPlannedOwnerValue(
            $owner,
            $ownerFieldName,
            $planned,
            function () use ($owner, $ownerFieldName, $action, $planned, $event): array {
                [$refusals, $fieldOf] = $this->collectFieldRefusals($owner, $ownerFieldName, $action, $planned);
                $event->setArgument('validationExceptions', $refusals);
                $this->eventDispatcher->dispatch($event, DataObjectEvents::PRE_UPDATE_VALIDATION_EXCEPTION);

                return $fieldOf;
            }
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
                $owner->getId(),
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
     * @param array{value: mixed}|null $planned
     *
     * @return array{0: ValidationException[], 1: array<int, string>} the refusals and the field of each
     */
    private function collectFieldRefusals(
        Concrete $owner,
        string $ownerFieldName,
        string $action,
        ?array $planned
    ): array {
        $omitMandatoryCheck = $owner->getOmitMandatoryCheck();
        $refusals = [];
        $fieldOf = [];
        foreach ($owner->getClass()->getFieldDefinitions() as $fieldDefinition) {
            $fieldName = $fieldDefinition->getName();

            try {
                if ($fieldName === $ownerFieldName) {
                    if ($action === 'add' && $planned !== null) {
                        $fieldDefinition->checkValidity($planned['value'], true);
                    }

                    continue;
                }

                $this->assertFieldValid($owner, $fieldDefinition, $omitMandatoryCheck);
            } catch (ValidationException $e) {
                $refusals[] = $e;
                $fieldOf[spl_object_id($e)] = $fieldName;
            }
        }

        return [$refusals, $fieldOf];
    }

    /**
     * Runs $fn while the owner field holds its planned value, the value it has when core's save validates it, and
     * restores the owner's own value after: the owner is written only once the edited object is saved.
     *
     * @param array{value: mixed}|null $planned
     */
    private function withPlannedOwnerValue(
        Concrete $owner,
        string $ownerFieldName,
        ?array $planned,
        callable $fn
    ): mixed {
        if ($planned === null) {
            return $fn();
        }

        $getter = 'get' . ucfirst($ownerFieldName);
        $setter = 'set' . ucfirst($ownerFieldName);

        // with inheritance the getter may return a parent's value, which is not the owner's own
        $ownValue = $owner->getClass()->getAllowInherit()
            ? $this->dataObjectServiceResolver->useInheritedValues(
                false,
                static fn (): mixed => $owner->$getter()
            )
            : $owner->$getter();
        $owner->$setter($planned['value']);

        try {
            return $fn();
        } finally {
            $owner->$setter($ownValue);
        }
    }

    /**
     * Mirrors the check of one field in core's Concrete::update.
     *
     * @throws ValidationException
     */
    private function assertFieldValid(Concrete $owner, Data $fieldDefinition, bool $omitMandatoryCheck): void
    {
        if (
            $fieldDefinition instanceof CalculatedValue
            || ($fieldDefinition instanceof ReverseObjectRelation
                && (!$fieldDefinition->getMandatory() || $omitMandatoryCheck))
            || $this->isValidUnloadedRelation($owner, $fieldDefinition, $omitMandatoryCheck)
        ) {
            return;
        }

        $getter = 'get' . ucfirst($fieldDefinition->getName());
        if (!method_exists($owner, $getter)) {
            return;
        }

        $params = $fieldDefinition instanceof Link ? ['resetInvalidFields' => true] : [];
        $value = $owner->$getter();

        try {
            $fieldDefinition->checkValidity($value, $omitMandatoryCheck, $params);
        } catch (ValidationException $e) {
            if (
                !$owner->getClass()->getAllowInherit()
                || !$fieldDefinition->supportsInheritance()
                || !$fieldDefinition->isEmpty($value)
            ) {
                throw $e;
            }

            $this->dataObjectServiceResolver->useInheritedValues(
                true,
                static fn () => $fieldDefinition->checkValidity($owner->$getter(), $omitMandatoryCheck, $params)
            );
        }
    }

    /**
     * As core's save: a lazy loaded relation not read in this request is judged by its stored rows instead of
     * loading every related element. A pre get value hook may replace the stored value, but as in core only
     * outside the admin.
     */
    private function isValidUnloadedRelation(Concrete $owner, Data $fieldDefinition, bool $omitMandatoryCheck): bool
    {
        return $fieldDefinition instanceof AbstractRelations
            && (!$owner instanceof PreGetValueHookInterface || $this->pimcoreResolver->inAdmin())
            && !$owner->isLazyKeyLoaded($fieldDefinition->getName())
            && UnloadedRelation::isValid(
                $fieldDefinition,
                $owner,
                [],
                $fieldDefinition->getMandatory() && !$omitMandatoryCheck,
                $this->concreteObjectResolver->doGetInheritedValues($owner),
                false
            );
    }

    /**
     * Mirrors core validation, which accepts an empty inheritable field when an ancestor provides a
     * value. Ancestors that lose their value in the same edit count with their planned value.
     *
     * @param array<int, mixed> $plannedValues
     */
    private function hasInheritedValue(
        Concrete $owner,
        Data $ownerFieldDefinition,
        string $getter,
        array $plannedValues
    ): bool {
        if (!$owner->getClass()->getAllowInherit() || !$ownerFieldDefinition->supportsInheritance()) {
            return false;
        }

        $parent = $owner->getNextParentForInheritance();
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
}

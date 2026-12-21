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

namespace Pimcore\Bundle\StudioBackendBundle\Workflow\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Event\PreResponse\WorkflowDetailsEvent;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Hydrator\WorkflowDetailsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\MappedParameter\WorkflowDetailsParameters;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Schema\WorkflowDetails;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use Pimcore\Workflow\Manager;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * @internal
 */
final readonly class WorkflowDetailsService implements WorkflowDetailsServiceInterface
{
    use ElementProviderTrait;

    private const string DEFAULT_MARKING_PROPERTY = 'marking';

    /**
     * Marking store types that keep the marking in one object property, passed as first argument.
     */
    private const array SINGLE_PROPERTY_MARKING_STORES = [
        'single_state',
        'multiple_state',
        'data_object_multiple_state',
    ];

    private const string SPLITTED_STATE_MARKING_STORE = 'data_object_splitted_state';

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private Manager $workflowManager,
        private SecurityServiceInterface $securityService,
        private ServiceResolverInterface $serviceResolver,
        private WorkflowDetailsHydratorInterface $hydrator,
        private array $workflowsConfig = [],
    ) {
    }

    /**
     * @return WorkflowDetails[]
     */
    public function getWorkflowDetails(
        WorkflowDetailsParameters $parameters,
        UserInterface $user
    ): array {
        $element = $this->getUserElement($parameters->getElementId(), $parameters->getElementType(), $user);
        $element->setUserModification($user->getId());

        return $this->getElementWorkflows($element, $user);
    }

    /**
     * @return WorkflowDetails[]
     */
    public function getElementWorkflows(ElementInterface $element, UserInterface $user): array
    {
        $this->securityService->hasElementModulePermission($element, $user);
        $this->securityService->hasElementPermission(
            $element,
            $user,
            ElementPermissions::VIEW_PERMISSION
        );

        $details =  [];
        $elementWorkflows = $this->workflowManager->getAllWorkflowsForSubject($element);
        foreach ($elementWorkflows as $workflow) {
            $workflowDetails = $this->hydrator->hydrate($element, $workflow);
            $this->eventDispatcher->dispatch(
                new WorkflowDetailsEvent($workflowDetails),
                WorkflowDetailsEvent::EVENT_NAME
            );

            $details[] = $workflowDetails;
        }

        return $details;
    }

    public function hasElementWorkflowsById(int $elementId, string $elementType, UserInterface $user): bool
    {
        return $this->hasElementWorkflows(
            $this->getUserElement($elementId, $elementType, $user)
        );
    }

    public function hasElementWorkflows(ElementInterface $element): bool
    {
        try {
            return count($this->workflowManager->getAllWorkflowsForSubject($element)) > 0;
        } catch (SyntaxError) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getMarkingFieldNames(Concrete $element): array
    {
        try {
            $workflows = $this->workflowManager->getAllWorkflowsForSubject($element);
        } catch (SyntaxError) {
            return [];
        }

        $fieldNames = [];
        foreach ($workflows as $workflow) {
            // The manager's config does not carry the marking store; Pimcore builds every workflow's marking store
            // from the configured workflows (%pimcore.workflow%), so read it from there first.
            $markingStore = $this->workflowsConfig[$workflow->getName()]['marking_store'] ?? null;
            if ($markingStore === null) {
                $config = $this->workflowManager->getWorkflowConfig($workflow->getName())->getWorkflowConfigArray();
                $markingStore = $config['marking_store'] ?? [];
            }

            if (!is_array($markingStore)) {
                continue;
            }

            foreach ($this->getMarkingStoreFieldNames($markingStore) as $fieldName) {
                $fieldNames[] = $fieldName;
            }
        }

        return array_values(array_unique($fieldNames));
    }

    /**
     * State table and custom marking store services do not keep the marking in a resolvable object field.
     *
     * @return string[]
     */
    private function getMarkingStoreFieldNames(array $markingStore): array
    {
        $type = $markingStore['type'] ?? null;
        $arguments = $markingStore['arguments'] ?? [];
        if (!is_array($arguments)) {
            $arguments = [$arguments];
        }

        if (in_array($type, self::SINGLE_PROPERTY_MARKING_STORES, true)) {
            $property = $arguments[0] ?? self::DEFAULT_MARKING_PROPERTY;

            return is_string($property) && $property !== '' ? [$property] : [];
        }

        if ($type !== self::SPLITTED_STATE_MARKING_STORE || !is_array($arguments[0] ?? null)) {
            return [];
        }

        $fieldNames = [];
        foreach ($arguments[0] as $property) {
            if (is_string($property) && $property !== '') {
                $fieldNames[] = $property;
            }
        }

        return $fieldNames;
    }

    /**
     * @throws NotFoundException
     */
    private function getUserElement(int $elementId, string $elementType, UserInterface $user): ElementInterface
    {
        $element = $this->getElement(
            $this->serviceResolver,
            $elementType,
            $elementId,
        );
        $version = $this->getLatestVersionForUser($element, $user);

        return $this->getVersionData($element, $version);
    }
}

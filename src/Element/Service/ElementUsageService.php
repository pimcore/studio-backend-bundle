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

namespace Pimcore\Bundle\StudioBackendBundle\Element\Service;

use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\JobStep;
use Pimcore\Bundle\GenericExecutionEngineBundle\Utils\Enums\SelectionProcessingMode;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Event\PreResponse\ElementUsageEvent;
use Pimcore\Bundle\StudioBackendBundle\Element\Event\PreResponse\ElementUsageItemEvent;
use Pimcore\Bundle\StudioBackendBundle\Element\ExecutionEngine\AutomationAction\Messenger\Messages\ElementUsageReplaceMessage;
use Pimcore\Bundle\StudioBackendBundle\Element\ExecutionEngine\Util\JobSteps;
use Pimcore\Bundle\StudioBackendBundle\Element\Hydrator\ElementUsageHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\MappedParameter\ReplaceAssignmentParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\MappedParameter\UsageParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ElementUsage;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ElementUsageBaseItem;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ElementUsageItem;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Config;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\Jobs;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Element\ElementDescriptor;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function count;

/**
 * @internal
 */
final readonly class ElementUsageService implements ElementUsageServiceInterface
{
    use ElementProviderTrait;

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private ServiceResolverInterface $serviceResolver,
        private ElementUsageHydratorInterface $elementUsageHydrator,
        private SecurityServiceInterface $securityService,
        private JobExecutionAgentInterface $jobExecutionAgent,
        private AssetServiceResolverInterface $assetServiceResolver,
        private DocumentServiceResolverInterface $documentServiceResolver,
        private DataObjectServiceResolverInterface $dataObjectServiceResolver
    ) {
    }

    public function createReplaceUsageJobRun(
        string $elementType,
        int $elementId,
        ReplaceAssignmentParameter $replaceAssignmentParameter
    ): int {

        $targetId = $replaceAssignmentParameter->getTargetId();
        $targetType = $replaceAssignmentParameter->getTargetType();

        if ($elementType !== $targetType) {
            throw new InvalidArgumentException('Source and target element types must match.');
        }

        if ($elementId === $targetId) {
            throw new InvalidArgumentException('Source and target element cannot be the same.');
        }

        // the job walks the dependants of the source and rewrites them to the target: both must be viewable
        $user = $this->securityService->getCurrentUser();
        foreach ([$elementId, $targetId] as $id) {
            $this->securityService->hasElementPermission(
                $this->getElement($this->serviceResolver, $elementType, $id),
                $user,
                ElementPermissions::VIEW_PERMISSION
            );
        }

        $elements  = $replaceAssignmentParameter->getElements();

        return $this->executeReplaceUsageJobRun(
            $targetType,
            $targetId,
            $elementType,
            $elementId,
            $elements
        );
    }

    public function replaceElementUsage(
        ElementInterface $sourceElement,
        ElementInterface $targetElement,
        ElementInterface $element,
        ?User $user = null
    ): void {
        $user = $this->resolveUser($user);
        if ($user === null) {
            return;
        }

        if (!$sourceElement->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)
            || !$targetElement->isAllowed(ElementPermissions::VIEW_PERMISSION, $user)
        ) {
            return;
        }

        // assets have no "save" workspace permission, saving an asset requires "publish"
        $permission = $element instanceof Asset
            ? ElementPermissions::PUBLISH_PERMISSION
            : ElementPermissions::SAVE_PERMISSION;
        if (!$element->isAllowed($permission, $user)) {
            return;
        }

        // saving a published element changes it live, which requires the publish permission
        // (document folders have no published state)
        if (($element instanceof Concrete
                || ($element instanceof Document && !$element instanceof DocumentFolder))
            && $element->isPublished()
            && !$element->isAllowed(ElementPermissions::PUBLISH_PERMISSION, $user)
        ) {
            return;
        }

        $rewriteConfig = [
            $this->getElementType($sourceElement, true) => [
                $sourceElement->getId() => $targetElement->getId(),
            ],
        ];

        $element = match(true) {
            $element instanceof Document =>
                $this->documentServiceResolver->rewriteIds(
                    $element, $rewriteConfig
                ),
            $element instanceof AbstractObject =>
                $this->dataObjectServiceResolver->rewriteIds(
                    $element, $rewriteConfig
                ),
            $element instanceof Asset =>
                $this->assetServiceResolver->rewriteIds(
                    $element, $rewriteConfig
                ),
            default =>
                throw new InvalidArgumentException('Invalid element type.'),
        };

        $element->setUserModification($user->getId());
        $element->save();
    }

    private function resolveUser(?User $user): ?User
    {
        if ($user !== null) {
            return $user;
        }

        try {
            $currentUser = $this->securityService->getCurrentUser();
        } catch (UserNotFoundException) {
            return null;
        }

        return $currentUser instanceof User ? $currentUser : null;
    }

    public function getElementById(
        string $elementType,
        int $elementId
    ): ElementInterface {
        return $this->getElement(
            $this->serviceResolver,
            $elementType,
            $elementId
        );
    }

    public function getUsages(
        string $elementType,
        int $elementId,
        UsageParameter $usageParameter
    ): ElementUsage {
        $element = $this->getElement(
            $this->serviceResolver,
            $elementType,
            $elementId
        );

        $hydratedUsageItems = [];
        $hasHidden = false;
        $limit = $usageParameter->getPageSize();
        $queryLimit = $limit;
        $total = $element->getDependencies()->getRequiredByTotalCount();
        $queryOffset = $this->getOffset($limit, $usageParameter->getPage());

        while (
            $this->continueCollectingUsageItems(
                $hydratedUsageItems,
                $limit,
                $queryOffset,
                $total
            )
        ) {
            $elements = $element->getDependencies()
                ->getRequiredByWithPath(
                    $queryOffset,
                    $queryLimit,
                    $usageParameter->getSortBy(),
                    $usageParameter->getSortOrder()
                );

            [$hydratedUsageItems, $currentHasHiddenValue] = $this->processElementUsage($elements);
            $hasHidden = $hasHidden || $currentHasHiddenValue;

            $queryOffset += count($elements);
            $queryLimit = $limit - count($hydratedUsageItems);
        }

        $hydratedUsageCollection = $this->elementUsageHydrator->hydrateUsage(
            $hydratedUsageItems,
            $hasHidden,
            $total
        );

        $this->eventDispatcher->dispatch(
            new ElementUsageEvent($hydratedUsageCollection),
            ElementUsageEvent::EVENT_NAME
        );

        return $hydratedUsageCollection;
    }

    /**
     * @param array<ElementInterface> $elements
     *
     * @return array{array<ElementUsageItem>, bool}
     */
    private function processElementUsage(array $elements): array
    {
        $hydratedUsageItems = [];
        $hasHidden = false;

        foreach ($elements as $el) {
            $item = $this->getElement(
                $this->serviceResolver,
                $el['type'],
                $el['id']
            );

            if ($item->isAllowed('list')) {
                $hydratedUsageItem = $this->elementUsageHydrator->hydrateUsageItem($item);

                $this->eventDispatcher->dispatch(
                    new ElementUsageItemEvent($hydratedUsageItem),
                    ElementUsageItemEvent::EVENT_NAME
                );

                $hydratedUsageItems[] = $hydratedUsageItem;
            } else {
                $hasHidden = true;
            }
        }

        return [$hydratedUsageItems, $hasHidden];
    }

    private function continueCollectingUsageItems(
        array $collectedItems,
        int $maxItemsToCollect,
        int $currentOffset,
        int $totalDependencies
    ): bool {
        return count($collectedItems) < $maxItemsToCollect && $currentOffset < $totalDependencies;
    }

    private function getOffset(int $limit, int $page): int
    {
        return ($page - 1) * $limit;
    }

    /**
     * @param array $elements
     */
    private function executeReplaceUsageJobRun(
        string $targetElementType,
        int $targetElementId,
        string $sourceElementType,
        int $sourceElementId,
        array $elements
    ): int {
        $job = new Job(
            Jobs::ELEMENT_USAGE_REPLACE->value,
            [
                new JobStep(
                    JobSteps::ELEMENT_USAGE_REPLACE->value,
                    ElementUsageReplaceMessage::class,
                    '',
                    [
                        self::REPLACE_ELEMENT_USAGE_TARGET_TYPE => $targetElementType,
                        self::REPLACE_ELEMENT_USAGE_TARGET_ID => $targetElementId,
                        self::REPLACE_ELEMENT_USAGE_SOURCE_TYPE => $sourceElementType,
                        self::REPLACE_ELEMENT_USAGE_SOURCE_ID => $sourceElementId,
                    ],
                    SelectionProcessingMode::ONCE
                ),
            ],
            $this->toElementDescriptors($elements)
        );

        $jobRun = $this->jobExecutionAgent->startJobExecution(
            $job,
            $this->securityService->getCurrentUser()->getId(),
            Config::CONTEXT_STOP_ON_ERROR->value
        );

        return $jobRun->getId();
    }

    /**
     * @return ElementDescriptor[]
     */
    private function toElementDescriptors(array $elements): array
    {
        return array_map(
            static function ($element) {
                if ($element instanceof ElementInterface || $element instanceof ElementUsageBaseItem) {
                    return new ElementDescriptor(
                        $element->getType(),
                        $element->getId()
                    );
                }

                throw new InvalidArgumentException('Invalid element type');
            },
            $elements
        );
    }
}

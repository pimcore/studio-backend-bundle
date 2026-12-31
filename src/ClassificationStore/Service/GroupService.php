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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Event\GroupEvent;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Event\GroupLayoutEvent;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\GroupHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\GroupLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\MappedParameter\LayoutParameter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\MappedParameter\ListClassificationStoreParameter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\GroupConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\GroupLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\KeyLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\KeyTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_map;
use function count;

/**
 * @internal
 */
final readonly class GroupService implements GroupServiceInterface
{
    public function __construct(
        private LayoutObjectResolverInterface $layoutObjectResolver,
        private GroupConfigRepositoryInterface $groupConfigRepository,
        private EventDispatcherInterface $eventDispatcher,
        private GroupHydratorInterface $groupHydrator,
        private KeyRelationResolverInterface $keyRelationResolver,
        private KeyGroupLayoutServiceInterface $keyGroupLayoutService,
        private GroupLayoutHydratorInterface $groupLayoutHydrator,
        private ClassDefinitionResolverInterface $classDefinitionResolver,
        private SubGroupLayoutResolverInterface $subGroupLayoutResolver,
        private LabelLanguageResolverInterface $labelLanguageResolver,
        private KeyTitleResolverInterface $keyTitleResolver,
        private GroupTitleResolverInterface $groupTitleResolver,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getGroups(ListClassificationStoreParameter $parameter): Collection
    {
        $allowedGroupIds = $this->getAllowedGroupIds($parameter);

        if (count($allowedGroupIds) === 0) {
            $allowedGroupIds = null;
        }

        $groups = $this->groupConfigRepository->getPaginatedGroupsByStore(
            $parameter->getStoreId(),
            $parameter,
            $allowedGroupIds,
            $parameter->getSearchTerm()
        );

        $hydratedGroups = [];
        foreach ($groups as $group) {
            $hydratedGroup = $this->groupHydrator->hydrate($group);
            $this->eventDispatcher->dispatch(
                new GroupEvent($hydratedGroup),
                GroupEvent::EVENT_NAME
            );
            $hydratedGroups[] = $hydratedGroup;
        }

        return new Collection(
            totalItems: $this->groupConfigRepository->getCountByStoreId($parameter->getStoreId()),
            items: $hydratedGroups
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getAllowedGroupIds(ListClassificationStoreParameter $parameter): array
    {
        if (!$parameter->getClassId()) {
            return [];
        }

        $class = $this->classDefinitionResolver->getById($parameter->getClassId());

        if (!$class) {
            throw new NotFoundException('Class', $parameter->getClassId());
        }

        $fieldDefinition = $class->getFieldDefinition($parameter->getFieldName());

        if (!$fieldDefinition instanceof Classificationstore) {
            throw new NotFoundException('field', $parameter->getFieldName());
        }

        return $fieldDefinition->getAllowedGroupIds();
    }

    /**
     * {@inheritdoc}
     */
    public function getLayoutDefinition(int $groupId, LayoutParameter $layoutParameter): GroupLayout
    {
        // the object first: a hidden one is refused before anything of the group is read
        $object = $this->layoutObjectResolver->resolve($layoutParameter->getObjectId());
        $keys = $this->keyRelationResolver->getByGroup($groupId);

        $language = $this->labelLanguageResolver->getLabelLanguage();

        // One statement for the whole group, instead of a label query per key.
        $this->keyGroupLayoutService->preloadKeyTitles(
            array_map(static fn (KeyGroupRelation $key): int => $key->getKeyId(), $keys),
            $language
        );

        // the group heading the hydrator below reports, so a key and its group cannot disagree
        $group = $this->groupConfigRepository->getById($groupId);
        $groupTitle = $this->groupTitleResolver->resolve($groupId, $language);

        $keyLayouts = [];
        foreach ($keys as $key) {
            $definition = $this->keyGroupLayoutService->getLayoutDefinition(
                $key,
                $layoutParameter->getFieldName(),
                $object
            );

            // one walk for the value and its provenance, so the two cannot disagree
            $resolvedTitle = $this->keyTitleResolver->resolve($key->getKeyId(), $language);
            // the description and the tooltip composed from it, off the preloaded rows - no statement
            $labels = $this->keyGroupLayoutService->resolveKeyLabels($key, $definition);

            $keyLayouts[] = new KeyLayout(
                id: $key->getKeyId(),
                name: $key->getName(),
                description: $labels->getDescription()->getValue() ?? '',
                definition: $definition,
                title: $resolvedTitle->getValue(),
                subGroup: $key->getSubGroup(),
                localized: $this->keyGroupLayoutService->getKeyLocalized($key->getKeyId()),
                variants: $this->keyGroupLayoutService->getKeyVariants($key->getKeyId()),
                defaultVariant: $this->keyGroupLayoutService->getKeyDefaultVariant($key->getKeyId()),
                defaultVariantLabel: $this->keyGroupLayoutService->getKeyDefaultVariantLabel($key->getKeyId()),
                titleTranslated: $resolvedTitle->isFromLabelRow(),
                descriptionTranslated: $labels->getDescription()->isFromLabelRow(),
                tooltipTranslated: $labels->isTooltipTranslated(),
                groupTitle: $groupTitle->getValue(),
                groupTitleTranslated: $groupTitle->isFromLabelRow(),
            );
        }

        $groupLayout = $this->groupLayoutHydrator->hydrate(
            $keyLayouts,
            $group,
            $this->subGroupLayoutResolver->resolve($keys, $group->getStoreId())
        );

        $this->eventDispatcher->dispatch(
            new GroupLayoutEvent($groupLayout),
            GroupLayoutEvent::EVENT_NAME
        );

        return $groupLayout;
    }
}

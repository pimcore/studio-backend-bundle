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

namespace Pimcore\Bundle\StudioBackendBundle\Class\Service;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Class\Event\CompactLayoutCollectionEvent;
use Pimcore\Bundle\StudioBackendBundle\Class\Hydrator\CompactLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\MappedParameter\TextLayoutPreviewParameters;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\CustomLayoutRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Schema\LayoutCompact;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Event\PreResponse\LayoutEvent;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Hydrator\ObjectLayoutHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Schema\Layout;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\CustomLayout;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Panel;
use Pimcore\Model\DataObject\ClassDefinition\Layout\Text;
use Pimcore\Model\DataObject\Concrete;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
final readonly class LayoutService implements LayoutServiceInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private ClassDefinitionRepositoryInterface $classDefinitionRepository,
        private DataObjectServiceInterface $dataObjectService,
        private CompactLayoutHydratorInterface $compactLayoutHydrator,
        private CustomLayoutRepositoryInterface $customLayoutRepository,
        private ObjectLayoutHydratorInterface $objectLayoutHydrator,
        private SecurityServiceInterface $securityService,
        private StoredDefinitionServiceInterface $storedDefinitionService,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getClassLayout(string $classId): Layout
    {
        // Return the stored definition: enrichment would render Text layout templates and resolve
        // dynamic options, and loading in admin mode would materialize display-only values (e.g.
        // the valid units of quantity value fields) — the class editor would then persist those
        // in place of the source.
        $class = $this->storedDefinitionService->loadStored(
            fn (): ClassDefinition => $this->classDefinitionRepository->getClassDefinitionById($classId)
        );
        $layout = $class->getLayoutDefinitions();
        if (!$layout instanceof Panel) {
            throw new NotFoundException(type: 'class layout for class definition', id: $classId);
        }

        $hydratedLayout = $this->objectLayoutHydrator->hydrateLayout($layout);
        $this->eventDispatcher->dispatch(new LayoutEvent($hydratedLayout), LayoutEvent::EVENT_NAME);

        return $hydratedLayout;
    }

    /**
     * {@inheritdoc}
     */
    public function getAllLayoutsCollection(): array
    {
        $compactLayouts = [];
        $mapping = [];
        $customLayouts = $this->customLayoutRepository->getAllCustomLayouts();
        foreach ($customLayouts as $layout) {
            $mapping[$layout->getClassId()][] = $layout;
        }

        $classDefinitions = $this->classDefinitionRepository->getClassDefinitions();

        foreach ($classDefinitions as $class) {
            if (!isset($mapping[$class->getId()])) {
                continue;
            }
            $classMapping = $mapping[$class->getId()];
            $compactLayouts[] = $this->hydrateCompactLayout($class);

            foreach ($classMapping as $layout) {
                $compactLayouts[] = $this->hydrateCompactLayout($class, $layout);
            }

        }

        return $compactLayouts;
    }

    public function getTextLayoutPreview(TextLayoutPreviewParameters $parameters): string
    {
        $object = $this->getPreviewObject($parameters);
        $textLayout = new Text();
        $textLayout->setName('textLayoutPreview' . $parameters->getClassName());
        $textLayout = $this->setPreviewRendering($textLayout, $parameters);
        if ($parameters->getHtml() !== null) {
            $textLayout->setHtml($parameters->getHtml());
        }

        try {
            return $textLayout->enrichLayoutDefinition($object, ['data' => $parameters->getRenderingData()])->getHtml();

        } catch (Exception $e) {
            throw new EnvironmentException($e->getMessage(), previous: $this->databaseCause($e));
        }
    }

    private function hydrateCompactLayout(
        ClassDefinition $classDefinition,
        ?CustomLayout $layout = null
    ): LayoutCompact {
        $compactLayout = $this->compactLayoutHydrator->hydrate($classDefinition, $layout);
        $this->eventDispatcher->dispatch(
            new CompactLayoutCollectionEvent($compactLayout),
            CompactLayoutCollectionEvent::EVENT_NAME
        );

        return $compactLayout;
    }

    /**
     * @throws ForbiddenException|NotFoundException
     */
    private function getPreviewObject(TextLayoutPreviewParameters $parameters): ?Concrete
    {
        if ($parameters->getPath() !== '' && $parameters->getPath() !== null) {
            $object = $this->dataObjectService->getDataObjectElementByPath(
                $this->securityService->getCurrentUser(),
                $parameters->getPath()
            );

            if (!$object instanceof Concrete) {
                return null;
            }

            return $object;
        }

        $this->classDefinitionRepository->getClassDefinition($parameters->getClassName());
        $className = '\\Pimcore\\Model\\DataObject\\' . ucfirst($parameters->getClassName());

        return new $className();
    }

    private function setPreviewRendering(Text $textLayout, TextLayoutPreviewParameters $parameters): Text
    {
        $renderingClass = $parameters->getRenderingClass();
        $renderingData = $parameters->getRenderingData() ?? '';
        if ($renderingClass === null || $renderingClass === '') {
            return $textLayout;
        }

        $textLayout->setRenderingClass($renderingClass);
        $textLayout->setRenderingData($renderingData);

        return $textLayout;
    }
}

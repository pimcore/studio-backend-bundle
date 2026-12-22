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

namespace Pimcore\Bundle\StudioBackendBundle\Grid\Column\Collector\DataObject;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ClassIdInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnCollectorInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\FolderIdInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\UseClassIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\UseFolderIdTrait;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\UseUserInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\UseUserTrait;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnConfiguration;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ClassDefinitionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ColumnConfigurationServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ColumnFieldDefinition;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\ClassDefinition\Layout;
use Psr\Log\LoggerInterface;
use function in_array;

/**
 * @internal
 */
final class FieldDefinitionCollector implements
    ColumnCollectorInterface,
    ClassIdInterface,
    FolderIdInterface,
    UseUserInterface
{
    use UseClassIdTrait;
    use UseFolderIdTrait;
    use UseUserTrait;

    /**
     * @var ColumnFieldDefinition[]
     */
    private array $groupedDefinitions = [];

    public function __construct(
        private readonly ClassDefinitionServiceInterface $classDefinitionService,
        private readonly ColumnConfigurationServiceInterface $columnConfigurationService,
        private readonly LoggerInterface $logger,
        private readonly KeyLocalizationResolverInterface $keyLocalizationResolver,
        private readonly array $skipFieldTypes = []
    ) {
    }

    public function getCollectorName(): string
    {
        return 'data-object-field-definition';
    }

    public function getColumnConfigurations(array $availableColumnDefinitions): array
    {
        // the collector is a shared service, do not return the columns of a previous call
        $this->groupedDefinitions = [];

        $layoutDefinitions = $this->classDefinitionService->getFilteredLayoutDefinitions(
            $this->getClassId(),
            $this->getFolderId(),
            $this->getUser()
        );

        $classDefinition = $this->classDefinitionService->getClassDefinition($this->getClassId());

        if ($layoutDefinitions === null) {
            return [];
        }

        $children = $layoutDefinitions->getChildren();

        $this->groupDefinitions($children, true, $classDefinition->getName(), false);

        return $this->buildColumnConfigurations();
    }

    private function groupDefinitions(
        array $definitions,
        bool $searchForGroup,
        string $defaultGroup,
        bool $localized
    ): void {
        foreach ($definitions as $definition) {
            if ($definition instanceof Layout) {
                $this->groupLayout($definition, $searchForGroup, $defaultGroup, $localized);

                continue;
            }

            if ($definition instanceof Localizedfields) {
                $this->groupDefinitions($definition->getChildren(), $searchForGroup, $defaultGroup, true);

                continue;
            }

            if (!$definition instanceof Data || !$this->isColumnField($definition)) {
                continue;
            }

            $this->groupedDefinitions[] = new ColumnFieldDefinition(
                $definition,
                [$defaultGroup],
                $this->isLocalizedField($definition, $localized)
            );
        }
    }

    /**
     * The first titled layout below the root names the group of everything inside it.
     */
    private function groupLayout(Layout $layout, bool $searchForGroup, string $defaultGroup, bool $localized): void
    {
        if ($searchForGroup && $layout->getTitle()) {
            $this->groupDefinitions($layout->getChildren(), false, $layout->getTitle(), $localized);

            return;
        }

        $this->groupDefinitions($layout->getChildren(), $searchForGroup, $defaultGroup, $localized);
    }

    /**
     * Object bricks have their own collector (ObjectbricksCollector); skipped field types and
     * invisible fields get no column.
     */
    private function isColumnField(Data $definition): bool
    {
        return !$definition instanceof Objectbricks
            && !in_array($definition->getFieldType(), $this->skipFieldTypes, true)
            && !$definition->getInvisible();
    }

    /**
     * The keys of a store decide their own languages, so the field's flag alone is not the answer.
     */
    private function isLocalizedField(Data $definition, bool $localized): bool
    {
        return $localized
            || ($definition instanceof Classificationstore
                && $this->keyLocalizationResolver->hasLocalizedKey($definition));
    }

    /**
     * @return ColumnConfiguration[]
     */
    private function buildColumnConfigurations(): array
    {
        $columns = [];
        foreach ($this->groupedDefinitions as $definition) {
            try {
                if ($definition->getFieldDefinition() instanceof Classificationstore) {
                    $columns[] = $this->columnConfigurationService->buildDataObjectAdapterColumnConfiguration(
                        $definition,
                        'dataobject.classificationstore'
                    );

                    continue;
                }

                $columns[] = $this->columnConfigurationService->buildDataObjectAdapterColumnConfiguration(
                    $definition,
                    'dataobject.adapter'
                );
            } catch (InvalidArgumentException $exception) {
                $this->logger->warning($exception->getMessage());

                continue;
            }

        }

        return $columns;
    }

    public function supportedElementTypes(): array
    {
        return [
            ElementTypes::TYPE_DATA_OBJECT,
        ];
    }
}

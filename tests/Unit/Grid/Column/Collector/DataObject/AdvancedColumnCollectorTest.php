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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Grid\Column\Collector\DataObject;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\ClassDefinitionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\Collector\DataObject\AdvancedColumnCollector;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnConfiguration;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\ClassDefinitionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\SystemColumnServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Service\TransformerLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ColumnFieldDefinition;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\SimpleField;
use Pimcore\Bundle\StudioBackendBundle\ObjectBrick\Service\ObjectBrickServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\ClassDefinition\Layout;
use Pimcore\Model\DataObject\Objectbrick\Definition as BrickDefinition;
use Pimcore\Model\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @internal
 */
final class AdvancedColumnCollectorTest extends Unit
{
    public function testGetColumnConfigurationsExcludesInvisibleSimpleFields(): void
    {
        $visibleField = $this->createInput('name', 'Name', false);
        $invisibleField = $this->createInput('series', 'Series', true);

        $collector = $this->createCollector([$visibleField, $invisibleField]);

        $config = $this->getAdvancedConfig($collector);

        $keys = $this->extractFieldKeys($config->getConfig()['simpleField']);

        $this->assertContains('name', $keys);
        $this->assertNotContains('series', $keys);
    }

    public function testGetColumnConfigurationsExcludesInvisibleRelationFields(): void
    {
        $invisibleRelation = new ManyToManyObjectRelation();
        $invisibleRelation->setName('relatedCars');
        $invisibleRelation->setTitle('Related cars');
        $invisibleRelation->setInvisible(true);

        $collector = $this->createCollector([$invisibleRelation]);

        $config = $this->getAdvancedConfig($collector);

        $this->assertSame([], $config->getConfig()['relationField']);
    }

    public function testGetColumnConfigurationsSkipsFolderPseudoClassInRelationField(): void
    {
        $relation = new ManyToManyObjectRelation();
        $relation->setName('relatedItems');
        $relation->setTitle('Related Items');
        $relation->setClasses([['classes' => 'folder']]);

        $collector = $this->createCollector([$relation]);

        $config = $this->getAdvancedConfig($collector);
        $relationFields = $config->getConfig()['relationField'];

        $this->assertCount(1, $relationFields);
        $this->assertSame([], $relationFields[0]->getClassIds());
        $this->assertSame([], $relationFields[0]->getFields());
    }

    public function testGetColumnConfigurationsProcessesRealClassAlongsideSkippedFolder(): void
    {
        $relation = new ManyToManyObjectRelation();
        $relation->setName('relatedItems');
        $relation->setTitle('Related Items');
        $relation->setClasses([
            ['classes' => 'folder'],
            ['classes' => 'Car'],
        ]);

        $realClassDefinition = new ClassDefinition();
        $realClassDefinition->setId('123');

        $layout = $this->makeEmpty(Layout::class, [
            'getChildren' => [$relation],
        ]);

        $collector = new AdvancedColumnCollector(
            $this->makeEmpty(ClassDefinitionServiceInterface::class, [
                'getFilteredLayoutDefinitions' => $layout,
            ]),
            $this->makeEmpty(ClassDefinitionRepositoryInterface::class, [
                'getClassDefinition' => $realClassDefinition,
            ]),
            $this->makeEmpty(TransformerLoaderInterface::class, [
                'loadTransformers' => [],
            ]),
            $this->makeEmpty(DefinitionResolverInterface::class),
            $this->makeEmpty(ObjectBrickServiceInterface::class),
            $this->makeEmpty(SystemColumnServiceInterface::class, [
                'getSystemColumnsForDataObjects' => [],
            ]),
            $this->createTranslator(),
        );
        $collector->setClassId('CAR');
        $collector->setFolderId(1);
        $collector->setUser($this->makeEmpty(UserInterface::class));

        $config = $this->getAdvancedConfig($collector);
        $relationFields = $config->getConfig()['relationField'];

        $this->assertCount(1, $relationFields);
        $this->assertSame(['123'], $relationFields[0]->getClassIds());
    }

    public function testGetColumnConfigurationsExposesClassificationStoreFieldAsMarkedSimpleField(): void
    {
        $simpleField = $this->createInput('name', 'Name', false);

        $classificationStore = new Classificationstore();
        $classificationStore->setName('csstore');
        $classificationStore->setTitle('Classification Store');
        $classificationStore->setStoreId(2);

        $collector = $this->createCollector([$simpleField, $classificationStore]);

        $config = $this->getAdvancedConfig($collector);

        // Classification store is offered as part of the simple fields, flagged with a marker
        $this->assertArrayNotHasKey('classificationStoreField', $config->getConfig());

        $simpleFields = $config->getConfig()['simpleField'];
        $this->assertContains('csstore', $this->extractFieldKeys($simpleFields));

        $classificationStoreField = null;
        foreach ($simpleFields as $field) {
            if ($field->getKey() === 'csstore') {
                $classificationStoreField = $field;

                break;
            }
        }

        $this->assertInstanceOf(SimpleField::class, $classificationStoreField);
        $this->assertSame(
            ['classificationStore' => true, 'storeId' => 2],
            $classificationStoreField->getConfig()
        );
    }

    public function testGetColumnConfigurationsSkipsRelationClassesThatNoLongerExist(): void
    {
        // Simulates a relation field still listing a class name that was since renamed away,
        // e.g. leftover from https://github.com/pimcore/platform-version/issues/171
        $relation = new ManyToManyObjectRelation();
        $relation->setName('manufacturer');
        $relation->setTitle('Manufacturer');
        $relation->setClasses([
            ['classes' => 'MissingClass'],
        ]);

        $classRepository = $this->makeEmpty(ClassDefinitionRepositoryInterface::class, [
            'getClassDefinition' => function (string $className): ClassDefinition {
                throw new NotFoundException('class definition', $className, 'class name');
            },
        ]);

        $collector = $this->createCollector([$relation], $classRepository);

        $config = $this->getAdvancedConfig($collector);

        $relationFields = $config->getConfig()['relationField'];
        $this->assertCount(1, $relationFields);
        $this->assertSame([], $relationFields[0]->getClassIds());
        $this->assertSame([], $relationFields[0]->getFields());
    }

    public function testGetColumnConfigurationsTranslatesSimpleFieldNames(): void
    {
        $collector = $this->createCollector(
            [
                $this->createInput('available', 'class.product.label.available', false),
                $this->createInput('plain', 'Plain title', false),
            ],
            translator: $this->createTranslator([
                'class.product.label.available' => 'Available',
            ])
        );

        $simpleFields = $this->getAdvancedConfig($collector)->getConfig()['simpleField'];

        $this->assertSame(
            ['available' => 'Available', 'plain' => 'Plain title'],
            $this->extractFieldNames($simpleFields)
        );
    }

    public function testGetColumnConfigurationsTranslatesTitlesWithTheAdminDomain(): void
    {
        $usedDomains = [];
        $translator = $this->makeEmpty(TranslatorInterface::class, [
            'trans' => static function (string $id, array $parameters = [], ?string $domain = null) use (&$usedDomains) {
                $usedDomains[] = $domain;

                return $id;
            },
        ]);

        $collector = $this->createCollector(
            [$this->createInput('available', 'class.product.label.available', false)],
            translator: $translator
        );

        $this->getAdvancedConfig($collector);

        $this->assertNotEmpty($usedDomains);
        $this->assertSame(['admin'], array_values(array_unique($usedDomains)));
    }

    public function testGetColumnConfigurationsTranslatesRelationFieldNameAndNestedFieldNames(): void
    {
        $relation = new ManyToManyObjectRelation();
        $relation->setName('related');
        $relation->setTitle('class.product.label.related');
        $relation->setClasses([['classes' => 'Product']]);

        $relatedClass = new ClassDefinition();
        $relatedClass->setId('PRD');

        $classRepository = $this->makeEmpty(ClassDefinitionRepositoryInterface::class, [
            'getClassDefinition' => $relatedClass,
        ]);

        $collector = $this->createCollector(
            [$relation, $this->createInput('available', 'class.product.label.available', false)],
            $classRepository,
            translator: $this->createTranslator([
                'class.product.label.related' => 'Related products',
                'class.product.label.available' => 'Available',
            ])
        );

        $relationFields = $this->getAdvancedConfig($collector)->getConfig()['relationField'];

        $this->assertCount(1, $relationFields);
        $this->assertSame('Related products', $relationFields[0]->getName());
        $this->assertSame('Available', $this->extractFieldNames($relationFields[0]->getFields())['available']);
    }

    public function testGetColumnConfigurationsTranslatesClassificationStoreName(): void
    {
        $classificationStore = new Classificationstore();
        $classificationStore->setName('csstore');
        $classificationStore->setTitle('class.product.label.store');
        $classificationStore->setStoreId(2);

        $collector = $this->createCollector(
            [$classificationStore],
            translator: $this->createTranslator(['class.product.label.store' => 'Store'])
        );

        $simpleFields = $this->getAdvancedConfig($collector)->getConfig()['simpleField'];

        $this->assertSame('Store', $this->extractFieldNames($simpleFields)['csstore']);
    }

    public function testGetColumnConfigurationsTranslatesObjectBrickFieldNames(): void
    {
        // setAllowedTypes() would try to load the brick definition from disk, so stub the getters instead
        $brickField = $this->makeEmpty(Objectbricks::class, [
            'getName' => 'bricks',
            'getTitle' => 'class.product.label.bricks',
            'getAllowedTypes' => ['PromoBrick'],
        ]);

        $brickDefinition = $this->makeEmpty(BrickDefinition::class, [
            'getLayoutDefinitions' => $this->makeEmpty(Layout::class),
        ]);

        $brickInput = $this->createInput('brickField', 'class.product.label.brick-field', false);

        $collector = $this->createCollector(
            [$brickField],
            objectBrickDefinitionResolver: $this->makeEmpty(DefinitionResolverInterface::class, [
                'getByKey' => $brickDefinition,
            ]),
            objectBrickService: $this->makeEmpty(ObjectBrickServiceInterface::class, [
                'getDataFields' => [new ColumnFieldDefinition($brickInput, ['PromoBrick'], false)],
            ]),
            translator: $this->createTranslator(['class.product.label.brick-field' => 'Brick field'])
        );

        $simpleFields = $this->getAdvancedConfig($collector)->getConfig()['simpleField'];

        $this->assertSame('Brick field', $this->extractFieldNames($simpleFields)['bricks.PromoBrick.brickField']);
    }

    private function createInput(string $name, string $title, bool $invisible): Input
    {
        $field = new Input();
        $field->setName($name);
        $field->setTitle($title);
        $field->setInvisible($invisible);

        return $field;
    }

    /**
     * @param array<int, mixed> $children
     */
    private function createCollector(
        array $children,
        ?ClassDefinitionRepositoryInterface $classRepository = null,
        ?DefinitionResolverInterface $objectBrickDefinitionResolver = null,
        ?ObjectBrickServiceInterface $objectBrickService = null,
        ?TranslatorInterface $translator = null,
    ): AdvancedColumnCollector {
        $layout = $this->makeEmpty(Layout::class, [
            'getChildren' => $children,
        ]);

        $collector = new AdvancedColumnCollector(
            $this->makeEmpty(ClassDefinitionServiceInterface::class, [
                'getFilteredLayoutDefinitions' => $layout,
            ]),
            $classRepository ?? $this->makeEmpty(ClassDefinitionRepositoryInterface::class),
            $this->makeEmpty(TransformerLoaderInterface::class, [
                'loadTransformers' => [],
            ]),
            $objectBrickDefinitionResolver ?? $this->makeEmpty(DefinitionResolverInterface::class),
            $objectBrickService ?? $this->makeEmpty(ObjectBrickServiceInterface::class),
            $this->makeEmpty(SystemColumnServiceInterface::class, [
                'getSystemColumnsForDataObjects' => [],
            ]),
            $translator ?? $this->createTranslator(),
        );

        $collector->setClassId('CAR');
        $collector->setFolderId(1);
        $collector->setUser($this->makeEmpty(UserInterface::class));

        return $collector;
    }

    private function getAdvancedConfig(AdvancedColumnCollector $collector): ColumnConfiguration
    {
        $configurations = $collector->getColumnConfigurations([]);

        $this->assertCount(1, $configurations);
        $this->assertSame('advanced', $configurations[0]->getKey());

        return $configurations[0];
    }

    /**
     * @param array<string, string> $translations
     */
    private function createTranslator(array $translations = []): TranslatorInterface
    {
        return $this->makeEmpty(TranslatorInterface::class, [
            'trans' => static fn (string $id): string => $translations[$id] ?? $id,
        ]);
    }

    /**
     * @param SimpleField[] $fields
     *
     * @return string[]
     */
    private function extractFieldKeys(array $fields): array
    {
        return array_map(static fn (SimpleField $field) => $field->getKey(), $fields);
    }

    /**
     * @param SimpleField[] $fields
     *
     * @return array<string, string> field key => name
     */
    private function extractFieldNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            $names[$field->getKey()] = $field->getName();
        }

        return $names;
    }
}

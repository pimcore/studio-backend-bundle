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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Data\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\AdvancedManyToManyObjectRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\AdvancedManyToManyRelationAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\MultiValueAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\TargetRefusalService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyObjectRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\MultiValue as MultiValueDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\UserInterface;
use function array_map;

/**
 * A `multiValue` key's inner type carries no name of its own: Studio's key dialog never writes one
 * into the delegate blob, and core builds the delegate from that blob as it stands, naming only the
 * wrapper. The advanced relation adapters name each relation's metadata after the definition they
 * are handed, so an unnamed delegate made every save of such a key end in a TypeError (HTTP 500).
 * The wrapper hands the inner type its own name, the key's, without renaming the stored delegate.
 *
 * @internal
 */
final class MultiValueAdvancedRelationAdapterTest extends Unit
{
    private const string KEY = 'f290_relation';

    /**
     * A key's name is a label, not an identifier (core keeps stores with names like this one).
     */
    private const string LABEL_KEY = 'Voltage Type';

    private const string CLASS_ID = 'F290';

    /**
     * @throws Exception
     */
    public function testAC1AdvancedManyToManyRelationMultiValueSlotsStoreAndReadBack(): void
    {
        $definition = $this->createMultiValue(new AdvancedManyToManyRelation());
        $innerAdapter = new AdvancedManyToManyRelationAdapter(
            $this->createRelationDataService(),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => fn (string $type, int $id): Concrete => $this->createObject($id),
            ]),
            new TargetRefusalService()
        );

        $this->assertSlotsStoreAndReadBack($definition, $innerAdapter, ElementMetadata::class);
    }

    /**
     * @throws Exception
     */
    public function testAC2AdvancedManyToManyObjectRelationMultiValueSlotsStoreAndReadBack(): void
    {
        $delegate = new AdvancedManyToManyObjectRelation();
        $delegate->setAllowedClassId(self::CLASS_ID);
        $definition = $this->createMultiValue($delegate);
        $innerAdapter = new AdvancedManyToManyObjectRelationAdapter(
            $this->makeEmpty(ConcreteObjectResolverInterface::class, [
                'getById' => fn (int $id): Concrete => $this->createObject($id),
            ]),
            $this->createRelationDataService(),
            new TargetRefusalService()
        );

        $this->assertSlotsStoreAndReadBack($definition, $innerAdapter, ObjectMetadata::class);
    }

    /**
     * @throws Exception
     */
    public function testAC1AdvancedManyToManyRelationSlotsStoreUnderALabelKeyName(): void
    {
        $definition = $this->createMultiValue(new AdvancedManyToManyRelation(), self::LABEL_KEY);
        $innerAdapter = new AdvancedManyToManyRelationAdapter(
            $this->createRelationDataService(),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => fn (string $type, int $id): Concrete => $this->createObject($id),
            ]),
            new TargetRefusalService()
        );

        $this->assertSlotsStoreAndReadBack($definition, $innerAdapter, ElementMetadata::class, self::LABEL_KEY);
    }

    /**
     * @throws Exception
     */
    public function testAC2AdvancedManyToManyObjectRelationSlotsStoreUnderALabelKeyName(): void
    {
        $delegate = new AdvancedManyToManyObjectRelation();
        $delegate->setAllowedClassId(self::CLASS_ID);
        $definition = $this->createMultiValue($delegate, self::LABEL_KEY);
        $innerAdapter = new AdvancedManyToManyObjectRelationAdapter(
            $this->makeEmpty(ConcreteObjectResolverInterface::class, [
                'getById' => fn (int $id): Concrete => $this->createObject($id),
            ]),
            $this->createRelationDataService(),
            new TargetRefusalService()
        );

        $this->assertSlotsStoreAndReadBack($definition, $innerAdapter, ObjectMetadata::class, self::LABEL_KEY);
    }

    /**
     * Any other inner type of a key named by a label is written, read and exported as before: the
     * name it is handed is not put through the identifier check of a class field's name.
     *
     * @throws Exception
     */
    public function testAC3InputInnerTypeOfALabelKeyIsWrittenReadAndExported(): void
    {
        $definition = new MultiValueDefinition();
        $definition->name = self::LABEL_KEY;
        $definition->setDelegate(new Input());
        $seen = [];
        $adapter = new MultiValueAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $this->makeEmpty(SetterDataInterface::class, [
                    'getDataForSetter' => static function (
                        Concrete $element,
                        Data $fieldDefinition,
                        string $key,
                        array $data
                    ) use (&$seen): mixed {
                        $seen[] = $fieldDefinition->getName();

                        return $data[$key];
                    },
                ]),
            ]),
            $this->makeEmpty(DataServiceInterface::class, [
                'getNormalizedValue' => static function (mixed $value, Data $fieldDefinition) use (&$seen): mixed {
                    $seen[] = $fieldDefinition->getName();

                    return $value;
                },
                'getExportFieldValue' => static function (
                    Concrete $object,
                    Data $fieldDefinition
                ) use (&$seen): string {
                    $seen[] = $fieldDefinition->getName();

                    return '230';
                },
            ])
        );

        $this->assertSame('230', $adapter->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $definition,
            self::LABEL_KEY,
            [self::LABEL_KEY => '230'],
            $this->makeEmpty(UserInterface::class)
        ));
        $this->assertSame('230', $adapter->normalize('230', $definition));
        $this->assertSame('230', $adapter->getExportData(
            $this->makeEmpty(Concrete::class),
            $definition,
            self::LABEL_KEY
        ));
        $this->assertSame([self::LABEL_KEY, self::LABEL_KEY, self::LABEL_KEY], $seen);
        $this->assertNull($definition->getDelegate()->getName(), 'the stored key definition is not changed');
    }

    /**
     * A plain (non-multiValue) advanced relation key is named by its own definition, as before.
     *
     * @throws Exception
     */
    public function testAC3PlainAdvancedRelationKeyKeepsItsOwnFieldName(): void
    {
        $definition = new AdvancedManyToManyRelation();
        $definition->setName('plain_relation');
        $definition->setColumns([['key' => 'note', 'type' => 'text', 'position' => 1]]);
        $adapter = new AdvancedManyToManyRelationAdapter(
            $this->createRelationDataService(),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => fn (string $type, int $id): Concrete => $this->createObject($id),
            ]),
            new TargetRefusalService()
        );

        $relations = $adapter->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $definition,
            'plain_relation',
            ['plain_relation' => [$this->createRelation(7, 'plain')]],
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertCount(1, $relations);
        $this->assertInstanceOf(ElementMetadata::class, $relations[0]);
        $this->assertSame('plain_relation', $relations[0]->getFieldname());
        $this->assertSame(7, $relations[0]->getElementId());
        $this->assertSame('plain', $relations[0]->getNote());
    }

    /**
     * A delegate that does carry a name (a key written by hand or by an older dialog) keeps it.
     *
     * @throws Exception
     */
    public function testAC3NamedMultiValueDelegateKeepsItsOwnName(): void
    {
        $delegate = new AdvancedManyToManyRelation();
        $delegate->setName('own_name');
        $definition = $this->createMultiValue($delegate);
        $seen = [];
        $adapter = new MultiValueAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $this->makeEmpty(SetterDataInterface::class, [
                    'getDataForSetter' => static function (
                        Concrete $element,
                        Data $fieldDefinition
                    ) use (&$seen): mixed {
                        $seen[] = $fieldDefinition->getName();

                        return null;
                    },
                ]),
            ]),
            $this->makeEmpty(DataServiceInterface::class)
        );

        $adapter->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $definition,
            self::KEY,
            [self::KEY => []],
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame(['own_name'], $seen);
    }

    /**
     * Writes a default and a variant slot through the wrapper, then reads both back through it.
     *
     * @param class-string<ElementMetadata|ObjectMetadata> $metadataClass
     *
     * @throws Exception
     */
    private function assertSlotsStoreAndReadBack(
        MultiValueDefinition $definition,
        SetterDataInterface $innerAdapter,
        string $metadataClass,
        string $key = self::KEY
    ): void {
        $readBy = [];
        $adapter = new MultiValueAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $innerAdapter,
            ]),
            $this->makeEmpty(DataServiceInterface::class, [
                'getNormalizedValue' => static function (
                    mixed $value,
                    Data $fieldDefinition
                ) use (&$readBy, $innerAdapter): mixed {
                    $readBy[] = $fieldDefinition->getName();

                    return $innerAdapter->normalize($value, $fieldDefinition);
                },
            ])
        );

        $slots = ['default' => 11, 'metric' => 12];
        $stored = [];
        foreach ($slots as $slot => $id) {
            $stored[$slot] = $adapter->getDataForSetter(
                $this->makeEmpty(Concrete::class),
                $definition,
                $key,
                [$key => [$this->createRelation($id, $slot)]],
                $this->makeEmpty(UserInterface::class)
            );
        }

        foreach ($slots as $slot => $id) {
            $this->assertCount(1, $stored[$slot], $slot);
            $this->assertInstanceOf($metadataClass, $stored[$slot][0], $slot);
            $this->assertSame($key, $stored[$slot][0]->getFieldname(), $slot);
            $this->assertSame($slot, $stored[$slot][0]->getNote(), $slot);
            $this->assertSame(
                [['id' => $id, 'fieldname' => $key, 'note' => $slot]],
                $adapter->normalize($stored[$slot], $definition),
                $slot
            );
        }

        $this->assertSame([$key, $key], $readBy, 'the inner type reads under the key\'s name');
        $this->assertNull(
            $definition->getDelegate()->getName(),
            'the stored key definition is not changed'
        );
    }

    private function createMultiValue(Data $delegate, string $key = self::KEY): MultiValueDefinition
    {
        $delegate->setColumns([['key' => 'note', 'type' => 'text', 'position' => 1]]);
        $definition = new MultiValueDefinition();
        // assigned the way core names a key: a label, which Data::setName() would refuse
        $definition->name = $key;
        $definition->setDelegate($delegate);

        return $definition;
    }

    private function createRelation(int $id, string $note): array
    {
        return ['element' => ['id' => $id, 'type' => 'object'], 'data' => ['note' => $note]];
    }

    /**
     * @throws Exception
     */
    private function createObject(int $id): Concrete
    {
        return $this->makeEmpty(Concrete::class, [
            'getId' => $id,
            'getClassName' => self::CLASS_ID,
        ]);
    }

    /**
     * @throws Exception
     */
    private function createRelationDataService(): RelationDataServiceInterface
    {
        return $this->makeEmpty(RelationDataServiceInterface::class, [
            'getSetterData' => static fn (
                Concrete $element,
                Data $fieldDefinition,
                mixed $adapter,
                bool $isPatch,
                ?array $fieldData
            ): ?array => $fieldData,
            'getAdvancedRelationElementsData' => static fn (array $relations): array => array_map(
                static fn (ElementMetadata|ObjectMetadata $relation): array => [
                    'id' => $relation instanceof ObjectMetadata
                        ? $relation->getObjectId()
                        : $relation->getElementId(),
                    'fieldname' => $relation->getFieldname(),
                    'note' => $relation->getNote(),
                ],
                $relations
            ),
        ]);
    }
}

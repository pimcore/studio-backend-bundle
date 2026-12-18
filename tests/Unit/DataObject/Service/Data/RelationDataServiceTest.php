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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service\Data;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\DataNormalizerInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\Data\RelationDataService;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Repository\RelatedElementRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\RelatedElementData;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\CoauthorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementIndexServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementPlacementPermissionServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSaveServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementSummaryDataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\AdapterLoaderInterface;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchService;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Service\PatchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\AdvancedManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyObjectRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ElementMetadata;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\LightweightRelationTestObject;
use Pimcore\Model\Element\ElementInterface;
use function array_column;
use function array_map;
use function get_class;

require_once __DIR__ . '/../../../../Support/Fixture/LightweightRelationTestObject.php';

/**
 * @internal
 */
final class RelationDataServiceTest extends Unit
{
    /**
     * Regression test: "add" on an advanced relation must keep the existing entries and their metadata.
     *
     * @throws Exception
     */
    public function testAdvancedAddKeepsExistingEntriesWithMetadata(): void
    {
        $result = $this->getAdvancedSetterData('add', [$this->newAdvancedEntry(3)], $this->frontAndRear());

        $this->assertSame([1, 2, 3], $this->extractElementIds($result));
        $this->assertSame(['position' => 'front'], $result[0]['data']);
        $this->assertSame(['position' => 'rear'], $result[1]['data']);
        $this->assertSame(['position' => 'roof'], $result[2]['data']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedAddKeepsDataOfAlreadyRelatedElement(): void
    {
        $result = $this->getAdvancedSetterData('add', [$this->newAdvancedEntry(2)], $this->frontAndRear());

        $this->assertSame([1, 2], $this->extractElementIds($result));
        $this->assertSame(['position' => 'front'], $result[0]['data']);
        $this->assertSame(['position' => 'rear'], $result[1]['data']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedAddKeepsRepeatedAssignments(): void
    {
        $result = $this->getAdvancedSetterData(
            'add',
            [$this->newAdvancedEntry(3)],
            $this->repeatedAssignments(),
            true
        );

        $this->assertSame([1, 1, 2, 3], $this->extractElementIds($result));
        $this->assertSame(['position' => 'front'], $result[0]['data']);
        $this->assertSame(['position' => 'back'], $result[1]['data']);
        $this->assertSame(['position' => 'rear'], $result[2]['data']);
        $this->assertSame(['position' => 'roof'], $result[3]['data']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedRemoveRemovesAllAssignmentsOfElement(): void
    {
        $result = $this->getAdvancedSetterData(
            'remove',
            [$this->newAdvancedEntry(1)],
            $this->repeatedAssignments(),
            true
        );

        $this->assertSame([2], $this->extractElementIds($result));
    }

    /**
     * @throws Exception
     */
    public function testAdvancedAddAppendsRepeatedAssignmentsWhenFieldAllowsThem(): void
    {
        $result = $this->getAdvancedSetterData('add', $this->roofAndBackOfElement3(), $this->frontAndRear(), true);

        $this->assertSame([1, 2, 3, 3], $this->extractElementIds($result));
        $this->assertSame(['position' => 'roof'], $result[2]['data']);
        $this->assertSame(['position' => 'back'], $result[3]['data']);
    }

    /**
     * Saving the same element twice would fail AbstractRelations::performMultipleAssignmentCheck().
     *
     * @throws Exception
     */
    public function testAdvancedAddAppendsElementOnceWhenFieldDisallowsRepeatedAssignments(): void
    {
        $result = $this->getAdvancedSetterData('add', $this->roofAndBackOfElement3(), $this->frontAndRear());

        $this->assertSame([1, 2, 3], $this->extractElementIds($result));
        $this->assertSame(['position' => 'roof'], $result[2]['data']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedRemoveKeepsRepeatedAssignmentsOfOtherElement(): void
    {
        $result = $this->getAdvancedSetterData(
            'remove',
            [$this->newAdvancedEntry(2)],
            $this->repeatedAssignments(),
            true
        );

        $this->assertSame([1, 1], $this->extractElementIds($result));
        $this->assertSame(['position' => 'front'], $result[0]['data']);
        $this->assertSame(['position' => 'back'], $result[1]['data']);
    }

    /**
     * Repeats left over from before the field disallowed multiple assignments would fail the save.
     *
     * @throws Exception
     */
    public function testAdvancedAddKeepsFirstOfRepeatedAssignmentsWhenFieldDisallowsThem(): void
    {
        $result = $this->getAdvancedSetterData('add', [$this->newAdvancedEntry(3)], $this->repeatedAssignments());

        $this->assertSame([1, 2, 3], $this->extractElementIds($result));
        $this->assertSame(['position' => 'front'], $result[0]['data']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedAddToFieldWithoutValue(): void
    {
        $result = $this->getAdvancedSetterData('add', [$this->newAdvancedEntry(3)], null);

        $this->assertSame([3], $this->extractElementIds($result));
    }

    /**
     * Regression test: "remove" on an advanced relation must only drop the given entries.
     *
     * @throws Exception
     */
    public function testAdvancedRemoveKeepsOtherEntriesWithMetadata(): void
    {
        $result = $this->getAdvancedSetterData('remove', [$this->newAdvancedEntry(1)], $this->frontAndRear());

        $this->assertSame([2], $this->extractElementIds($result));
        $this->assertSame(['position' => 'rear'], $result[0]['data']);
        $this->assertSame('/cars/2', $result[0]['element']['fullPath']);
    }

    /**
     * @throws Exception
     */
    public function testAdvancedRemoveMatchesByElementIdAndType(): void
    {
        $entry = $this->newAdvancedEntry(1);
        $entry['element']['type'] = 'asset';

        $result = $this->getAdvancedSetterData('remove', [$entry], $this->frontAndRear());

        $this->assertSame([1, 2], $this->extractElementIds($result));
    }

    /**
     * @throws Exception
     */
    public function testAdvancedReplaceReturnsOnlyNewEntries(): void
    {
        $result = $this->getAdvancedSetterData('replace', [$this->newAdvancedEntry(3)], $this->frontAndRear());

        $this->assertSame([3], $this->extractElementIds($result));
    }

    /**
     * @throws Exception
     */
    public function testSimpleAddKeepsExistingEntriesAndAppendsRepeatedElementOnce(): void
    {
        $result = $this->createService()->getSetterData(
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(Data::class, ['getName' => 'relations']),
            $this->makeEmpty(DataNormalizerInterface::class, [
                'normalize' => [$this->relatedElement(1), $this->relatedElement(2)],
            ]),
            true,
            ['action' => 'add', 'data' => [['id' => 3, 'type' => 'object'], ['id' => 3, 'type' => 'object']]],
            null
        );

        $this->assertSame([1, 2, 3], array_column($result, 'id'));
    }

    /**
     * @throws Exception
     */
    public function testRelatedElementsAreBuiltFromTheSummaries(): void
    {
        $summaries = [$this->makeSummary(1), $this->makeSummary(2)];
        $service = $this->lightweightCreateService($built);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            $this->makeField(optimized: true, summaries: $summaries),
            'objects'
        );

        $this->assertSame($summaries, $built);
        $this->assertSame([1, 2], array_map(static fn (RelatedElementData $d) => $d->getId(), $data));
    }

    /**
     * @throws Exception
     */
    /**
     * GHSA-pg5f-74vr-w237: the lightweight path hands out nothing but id and type of a target the
     * user may not view.
     *
     * @throws Exception
     */
    public function testLightweightRelationTargetsWithoutViewAccessAreWithheld(): void
    {
        $service = $this->createServiceWithViewAccess(static fn (int $id): bool => $id !== 2);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            $this->makeField(optimized: true, summaries: [$this->makeSummary(1), $this->makeSummary(2)]),
            'objects'
        );

        $this->assertSame(['Product', ''], array_map(static fn (RelatedElementData $d) => $d->getSubtype(), $data));
        $this->assertNotSame('', $data[0]->getFullPath());
        $this->assertSame('', $data[1]->getFullPath());
        $this->assertNull($data[1]->getIsPublished());
        $this->assertFalse($data[1]->getHasViewAccess());
        $this->assertSame(2, $data[1]->getId());
    }

    /**
     * @throws Exception
     */
    public function testLoadedRelationTargetsWithoutViewAccessAreWithheld(): void
    {
        $service = $this->createServiceWithViewAccess(static fn (int $id): bool => $id !== 2);

        $data = $service->getRelationElementsData([
            $this->makeEmpty(Concrete::class, ['getId' => 1]),
            $this->makeEmpty(Concrete::class, ['getId' => 2]),
        ]);

        $this->assertSame('/objects/1', $data[0]->getFullPath());
        $this->assertTrue($data[0]->getHasViewAccess());
        $this->assertSame('', $data[1]->getFullPath());
        $this->assertSame('', $data[1]->getSubtype());
        $this->assertNull($data[1]->getIsPublished());
        $this->assertFalse($data[1]->getHasViewAccess());
    }

    /**
     * @throws Exception
     */
    public function testAdvancedRelationTargetWithoutViewAccessIsWithheld(): void
    {
        $service = $this->createServiceWithViewAccess(static fn (int $id): bool => false);
        $metadata = $this->makeEmpty(ObjectMetadata::class, [
            'getElement' => $this->makeEmpty(Concrete::class, ['getId' => 2]),
            'getFieldname' => 'items',
            'getColumns' => ['theme'],
            'getData' => ['theme' => 'B'],
        ]);

        $row = $service->getAdvancedRelationElementData($metadata);

        $this->assertSame('', $row['element']->getFullPath());
        $this->assertSame('', $row['element']->getSubtype());
        $this->assertFalse($row['element']->getHasViewAccess());
        $this->assertSame(['theme' => 'B'], $row['data']);
    }

    /**
     * An element data service that describes loaded elements and summaries alike and decides view
     * access by the element id.
     *
     * @param callable(int): bool $hasViewAccess
     *
     * @throws Exception
     */
    private function createServiceWithViewAccess(callable $hasViewAccess): RelationDataService
    {
        $describe = static fn (int $id): RelatedElementData => new RelatedElementData(
            $id,
            'object',
            'Product',
            '/objects/' . $id,
            true,
            $hasViewAccess($id)
        );
        $elementDataService = $this->makeEmpty(ElementSummaryDataServiceInterface::class, [
            'getRelatedElementData' => static fn (ElementInterface $element) => $describe($element->getId()),
            'getRelatedElementDataFromSummary' => static fn (array $summary) => $describe($summary['id']),
        ]);

        return new RelationDataService(
            $elementDataService,
            $this->makeEmpty(PatchServiceInterface::class),
            $this->makeEmpty(ConcreteObjectResolverInterface::class),
            $this->makeEmpty(RelatedElementRepositoryInterface::class)
        );
    }

    public function testNoRelationsYieldAnEmptyListWithoutInheritance(): void
    {
        $service = $this->lightweightCreateService($built);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            $this->makeField(optimized: true, summaries: []),
            'objects'
        );

        $this->assertSame([], $data);
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenTheFlagIsNotSet(): void
    {
        $service = $this->lightweightCreateService($built);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            $this->makeField(optimized: false, summaries: [$this->makeSummary(1)]),
            'objects'
        );

        $this->assertNull($data);
        $this->assertSame([], $built);
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedForFieldsWithoutLightweightLoading(): void
    {
        $service = $this->lightweightCreateService($built);

        $this->assertNull($service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            new Input(),
            'title'
        ));
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenTheValueIsAlreadyInMemory(): void
    {
        $service = $this->lightweightCreateService($built);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: true, allowInherit: false),
            $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]),
            'objects'
        );

        $this->assertNull($data);
        $this->assertSame([], $built);
    }

    /**
     * @throws Exception
     */
    public function testEmptyValueIsInheritedFromTheNearestAncestorWithRelations(): void
    {
        $service = $this->lightweightCreateService($built, inheritedValues: true);
        $grandparent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 1);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5, parent: $grandparent);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [1 => [$this->makeSummary(7)], 5 => [], 10 => []]);

        $data = $service->getLightweightRelationData($object, $field, 'objects');

        $this->assertSame([7], array_map(static fn (RelatedElementData $d) => $d->getId(), $data));
    }

    /**
     * @throws Exception
     */
    public function testEmptyValueStaysEmptyWhileInheritedValuesAreNotInUse(): void
    {
        $service = $this->lightweightCreateService($built, inheritedValues: false);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [$this->makeSummary(7)], 10 => []]);

        $this->assertSame([], $service->getLightweightRelationData($object, $field, 'objects'));
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenAnAncestorValueIsAlreadyInMemory(): void
    {
        $service = $this->lightweightCreateService($built, inheritedValues: true);
        $parent = $this->makeObject(lazyKeyLoaded: true, allowInherit: true, id: 5);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [$this->makeSummary(7)], 10 => []]);

        $this->assertNull($service->getLightweightRelationData($object, $field, 'objects'));
    }

    /**
     * @throws Exception
     */
    public function testOwnRelationsAreNotInherited(): void
    {
        $service = $this->lightweightCreateService($built);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [$this->makeSummary(7)], 10 => [$this->makeSummary(1)]]);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(resolveInheritedValue: true));

        $this->assertSame(10, $data->getObjectId());
        $this->assertFalse($data->isInherited());
        $this->assertTrue($data->isInheritable());
        $this->assertSame([7], array_map(static fn (RelatedElementData $d) => $d->getId(), $data->getInheritedValue()));
    }

    /**
     * @throws Exception
     */
    public function testInheritedRelationsNameTheirOrigin(): void
    {
        $service = $this->lightweightCreateService($built);
        $grandparent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 1);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5, parent: $grandparent);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [1 => [$this->makeSummary(7)], 5 => [], 10 => []]);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(resolveInheritedValue: true));

        $this->assertSame(1, $data->getObjectId());
        $this->assertTrue($data->isInherited());
        $this->assertSame([7], array_map(static fn (RelatedElementData $d) => $d->getId(), $data->getInheritedValue()));
    }

    /**
     * @throws Exception
     */
    public function testInheritedRelationsOfAnAncestorTheUserMayNotViewAreNotInTheDetailData(): void
    {
        $service = $this->lightweightCreateService($built, inheritedValues: true);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5);
        $parent->setViewAllowed(false);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [$this->makeSummary(7)], 10 => []]);

        $this->assertSame([], $service->getLightweightRelationData($object, $field, 'objects'));
    }

    /**
     * @throws Exception
     */
    public function testRelationsOfAnAncestorTheUserMayNotViewAreNotInherited(): void
    {
        $service = $this->lightweightCreateService($built);
        $grandparent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 1);
        $grandparent->setViewAllowed(false);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5, parent: $grandparent);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [1 => [$this->makeSummary(7)], 5 => [], 10 => []]);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(resolveInheritedValue: true));

        $this->assertSame(1, $data->getObjectId());
        $this->assertTrue($data->isInherited());
        $this->assertNull($data->getInheritedValue());
    }

    /**
     * @throws Exception
     */
    public function testAncestorRelationsAreReadOnceForAnInheritedValue(): void
    {
        $service = $this->lightweightCreateService($built);
        $grandparent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 1);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5, parent: $grandparent);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [1 => [$this->makeSummary(7)], 5 => [], 10 => []], reads: $reads);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(resolveInheritedValue: true));

        $this->assertSame([7], array_map(static fn (RelatedElementData $d) => $d->getId(), $data->getInheritedValue()));
        $this->assertSame([10 => 1, 5 => 1, 1 => 1], $reads);
    }

    /**
     * @throws Exception
     */
    public function testWithoutAnyRelationsTheTerminalAncestorIsTheOrigin(): void
    {
        $service = $this->lightweightCreateService($built);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [], 10 => []]);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(resolveInheritedValue: true));

        $this->assertSame(5, $data->getObjectId());
        $this->assertTrue($data->isInherited());
        $this->assertNull($data->getInheritedValue());
    }

    /**
     * @throws Exception
     */
    public function testInheritedValueIsNotResolvedUnlessRequested(): void
    {
        $service = $this->lightweightCreateService($built);
        $parent = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 5);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true, id: 10, parent: $parent);
        $field = $this->makeFieldPerObject(optimized: true, summaries: [5 => [$this->makeSummary(7)], 10 => []]);

        $data = $service->getLightweightInheritanceData($object, $field, 'objects');

        $this->assertSame(5, $data->getObjectId());
        $this->assertNull($data->getInheritedValue());
        $this->assertSame([], $built);
    }

    /**
     * @throws Exception
     */
    public function testRegularInheritanceResolutionIsUsedInsideContainers(): void
    {
        $service = $this->lightweightCreateService($built);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: true);
        $field = $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]);

        $this->assertNull($service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(language: 'en')));
        $this->assertNull($service->getLightweightInheritanceData($object, $field, 'objects', new FieldContextData(contextObject: $object)));
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenTheGetterIsNotTheGeneratedOne(): void
    {
        $customClass = get_class(new class() extends LightweightRelationTestObject {
            public function getObjects(): ?array
            {
                return [];
            }
        });
        $service = $this->lightweightCreateService($built);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: false, objectClass: $customClass);
        $field = $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]);

        $this->assertNull($service->getLightweightRelationData($object, $field, 'objects'));
        $this->assertNull($service->getLightweightInheritanceData($object, $field, 'objects'));
        $this->assertSame([], $built);
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenTheGenericGetterIsOverridden(): void
    {
        $customClass = get_class(new class() extends LightweightRelationTestObject {
            public function get(string $fieldName, ?string $language = null): mixed
            {
                return [];
            }
        });
        $service = $this->lightweightCreateService($built);
        $object = $this->makeObject(lazyKeyLoaded: false, allowInherit: false, objectClass: $customClass);
        $field = $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]);

        $this->assertNull($service->getLightweightRelationData($object, $field, 'objects'));
        $this->assertNull($service->getLightweightInheritanceData($object, $field, 'objects'));
        $this->assertSame([], $built);
    }

    /**
     * @throws Exception
     */
    public function testRegularLoadingIsUsedWhenTheElementDataServiceCannotDescribeSummaries(): void
    {
        $elementDataService = $this->makeEmpty(ElementDataServiceInterface::class);
        $service = new RelationDataService(
            $elementDataService,
            $this->makeEmpty(PatchServiceInterface::class),
            $this->makeEmpty(ConcreteObjectResolverInterface::class),
            $this->makeEmpty(RelatedElementRepositoryInterface::class)
        );

        $this->assertNull($service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: false),
            $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]),
            'objects'
        ));
    }

    /**
     * @throws Exception
     */
    public function testOwnRelationsAreUsedWithInheritance(): void
    {
        $service = $this->lightweightCreateService($built);

        $data = $service->getLightweightRelationData(
            $this->makeObject(lazyKeyLoaded: false, allowInherit: true),
            $this->makeField(optimized: true, summaries: [$this->makeSummary(1)]),
            'objects'
        );

        $this->assertCount(1, $data);
    }

    /**
     * @param array<int, array<string, mixed>>|null $built
     *
     * @throws Exception
     */
    private function lightweightCreateService(?array &$built = null, bool $inheritedValues = false): RelationDataService
    {
        $built = [];
        $elementDataService = $this->makeEmpty(ElementSummaryDataServiceInterface::class, [
            'getRelatedElementDataFromSummary' => function (array $summary) use (&$built): RelatedElementData {
                $built[] = $summary;

                return new RelatedElementData($summary['id'], 'object', 'Product', $summary['fullpath']);
            },
        ]);
        $concreteObjectResolver = $this->makeEmpty(ConcreteObjectResolverInterface::class, [
            'doGetInheritedValues' => $inheritedValues,
        ]);

        return new RelationDataService(
            $elementDataService,
            $this->makeEmpty(PatchServiceInterface::class),
            $concreteObjectResolver,
            $this->makeEmpty(RelatedElementRepositoryInterface::class)
        );
    }

    /**
     * @param array<int, array<string, mixed>> $summaries
     *
     * @throws Exception
     */
    private function makeField(bool $optimized, array $summaries): ManyToManyObjectRelation
    {
        return $this->makeEmpty(ManyToManyObjectRelation::class, [
            'isOptimizedAdminLoading' => $optimized,
            'supportsInheritance' => true,
            'loadRelationSummaries' => $summaries,
        ]);
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $summaries summaries keyed by the id of the object they belong to
     * @param array<int, int>|null $reads how often the relation rows of each object were read
     *
     * @throws Exception
     */
    private function makeFieldPerObject(bool $optimized, array $summaries, ?array &$reads = null): ManyToManyObjectRelation
    {
        $reads = [];

        return $this->makeEmpty(ManyToManyObjectRelation::class, [
            'isOptimizedAdminLoading' => $optimized,
            'supportsInheritance' => true,
            'loadRelationSummaries' => static function (Concrete $object) use ($summaries, &$reads): array {
                $reads[$object->getId()] = ($reads[$object->getId()] ?? 0) + 1;

                return $summaries[$object->getId()] ?? [];
            },
        ]);
    }

    /**
     * @throws Exception
     */
    private function makeObject(
        bool $lazyKeyLoaded,
        bool $allowInherit,
        int $id = 10,
        ?Concrete $parent = null,
        ?string $objectClass = null
    ): LightweightRelationTestObject {
        $class = new ClassDefinition();
        $class->setAllowInherit($allowInherit);

        $objectClass ??= LightweightRelationTestObject::class;
        /** @var LightweightRelationTestObject $object */
        $object = new $objectClass();
        $object->setId($id);
        $object->setClass($class);
        $object->setLazyKeyLoaded($lazyKeyLoaded);
        $object->setNextParentForInheritance($parent);

        return $object;
    }

    /**
     * @return array<string, mixed>
     */
    private function makeSummary(int $id): array
    {
        return [
            'id' => $id,
            'parentId' => 1,
            'type' => 'object',
            'subtype' => 'object',
            'className' => 'Product',
            'fullpath' => '/products/p' . $id,
            'filename' => 'p' . $id,
            'published' => true,
        ];
    }

    /**
     * @throws Exception
     */
    private function getAdvancedSetterData(
        string $action,
        array $newEntries,
        ?array $existing,
        bool $allowMultipleAssignments = false
    ): array {
        return $this->createService()->getSetterData(
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(AdvancedManyToManyRelation::class, [
                'getName' => 'relations',
                'getAllowMultipleAssignments' => $allowMultipleAssignments,
            ]),
            $this->makeEmpty(DataNormalizerInterface::class, ['normalize' => $existing]),
            true,
            ['action' => $action, 'data' => $newEntries],
            null,
            true
        );
    }

    /**
     * Shape produced by RelationDataService::getAdvancedRelationElementData() via the adapter's normalize().
     */
    private function existingAdvancedEntry(int $id, array $data): array
    {
        return [
            'element' => $this->relatedElement($id),
            'fieldName' => 'relations',
            'columns' => ['position'],
            'data' => $data,
        ];
    }

    private function frontAndRear(): array
    {
        return [
            $this->existingAdvancedEntry(1, ['position' => 'front']),
            $this->existingAdvancedEntry(2, ['position' => 'rear']),
        ];
    }

    private function roofAndBackOfElement3(): array
    {
        $back = $this->newAdvancedEntry(3);
        $back['data'] = ['position' => 'back'];

        return [$this->newAdvancedEntry(3), $back];
    }

    private function repeatedAssignments(): array
    {
        return [
            $this->existingAdvancedEntry(1, ['position' => 'front']),
            $this->existingAdvancedEntry(1, ['position' => 'back']),
            $this->existingAdvancedEntry(2, ['position' => 'rear']),
        ];
    }

    /**
     * Patch entry of an advanced relation, reduced to the keys that are read (the Studio UI sends more).
     */
    private function newAdvancedEntry(int $id): array
    {
        return [
            'element' => ['id' => $id, 'type' => 'object', 'fullPath' => '/cars/' . $id],
            'data' => ['position' => 'roof'],
        ];
    }

    private function relatedElement(int $id): RelatedElementData
    {
        return new RelatedElementData($id, 'object', 'Car', '/cars/' . $id, true);
    }

    private function extractElementIds(array $result): array
    {
        return array_column(array_column($result, 'element'), 'id');
    }

    /**
     * Regression test: a version keeps a null for a related element that was deleted afterwards
     * (pimcore/service-operations#1286); it must be skipped instead of failing the whole version.
     *
     * @throws Exception
     */
    public function testRelationElementsDataSkipsElementsThatCanNotBeLoaded(): void
    {
        $element = $this->makeEmpty(Concrete::class, ['getId' => 7]);
        $service = new RelationDataService(
            $this->makeEmpty(ElementDataServiceInterface::class, [
                'getRelatedElementData' => static fn (Concrete $element) => new RelatedElementData(
                    $element->getId(),
                    'object',
                    'Car',
                    '/cars/seven'
                ),
            ]),
            $this->makeEmpty(PatchServiceInterface::class),
            $this->makeEmpty(ConcreteObjectResolverInterface::class),
            $this->makeEmpty(RelatedElementRepositoryInterface::class)
        );

        $data = $service->getRelationElementsData([null, $element, null]);

        $this->assertSame([7], array_map(static fn (RelatedElementData $d) => $d->getId(), $data));
    }

    /**
     * @throws Exception
     */
    private function createService(): RelationDataService
    {
        $patchService = new PatchService(
            adapterLoader: $this->makeEmpty(AdapterLoaderInterface::class),
            dataAdapterService: $this->makeEmpty(DataAdapterServiceInterface::class),
            elementService: $this->makeEmpty(ElementServiceInterface::class),
            jobExecutionAgent: $this->makeEmpty(JobExecutionAgentInterface::class),
            indexService: $this->makeEmpty(ElementIndexServiceInterface::class),
            elementSaveService: $this->makeEmpty(ElementSaveServiceInterface::class),
            securityService: $this->makeEmpty(SecurityServiceInterface::class),
            coauthorService: $this->makeEmpty(CoauthorServiceInterface::class),
            placementPermissionService: $this->makeEmpty(ElementPlacementPermissionServiceInterface::class),
        );

        return new RelationDataService(
            $this->makeEmpty(ElementDataServiceInterface::class),
            $patchService,
            $this->makeEmpty(ConcreteObjectResolverInterface::class),
            $this->makeEmpty(RelatedElementRepositoryInterface::class)
        );
    }

    public function testAdvancedRelationRowsComeFromSummariesWithoutLoadingElements(): void
    {
        $repository = $this->makeEmpty(RelatedElementRepositoryInterface::class, [
            'getRelatedElementSummaries' => Expected::once(function (string $type, array $ids): array {
                $this->assertSame('object', $type);
                $this->assertSame([10, 11, 12], $ids);

                return [
                    11 => $this->makeAdvancedSummary(11, 'object', '/products/b', false),
                    10 => $this->makeAdvancedSummary(10, 'object', '/products/a', true),
                ];
            }),
        ]);

        // The relation targets are only known by id here: getObject()/getElement() would load the
        // object, which a unit test without a booted kernel cannot do.
        $relations = [
            $this->objectMetadata(10, ['theme' => 'A']),
            $this->objectMetadata(11, ['theme' => 'B']),
            $this->objectMetadata(12, ['theme' => 'deleted target']),
        ];

        $result = $this->createAdvancedService($repository)->getAdvancedRelationElementsData($relations);

        $this->assertCount(2, $result);
        $this->assertSame('/products/a', $result[0]['element']->getFullPath());
        $this->assertTrue($result[0]['element']->getHasViewAccess());
        $this->assertSame(['theme' => 'A'], $result[0]['data']);
        $this->assertSame('items', $result[0]['fieldName']);
        $this->assertSame(['theme'], $result[0]['columns']);
        $this->assertFalse($result[1]['element']->getHasViewAccess(), 'view access from the summary service');
        // GHSA-pg5f-74vr-w237: the path of a target without view access is withheld.
        $this->assertSame('', $result[1]['element']->getFullPath());
    }

    public function testAdvancedRelationsOfMixedElementTypesUseOneQueryPerType(): void
    {
        $calls = [];
        $repository = $this->makeEmpty(RelatedElementRepositoryInterface::class, [
            'getRelatedElementSummaries' => Expected::exactly(2, function (string $type, array $ids) use (&$calls): array {
                $calls[$type] = $ids;

                return match ($type) {
                    'asset' => [5 => $this->makeAdvancedSummary(5, 'asset', '/images/a.jpg', true)],
                    'object' => [7 => $this->makeAdvancedSummary(7, 'object', '/products/c', true)],
                };
            }),
        ]);

        $relations = [
            $this->elementMetadata('asset', 5),
            $this->elementMetadata('object', 7),
            $this->elementMetadata('asset', 5),
        ];

        $result = $this->createAdvancedService($repository)->getAdvancedRelationElementsData($relations);

        $this->assertSame(['asset' => [5], 'object' => [7]], $calls);
        $this->assertSame(
            ['/images/a.jpg', '/products/c', '/images/a.jpg'],
            array_map(static fn (array $row) => $row['element']->getFullPath(), $result)
        );
    }

    public function testNoQueryForEmptyAdvancedRelations(): void
    {
        $repository = $this->makeEmpty(RelatedElementRepositoryInterface::class, [
            'getRelatedElementSummaries' => Expected::never(),
        ]);

        $this->assertSame([], $this->createAdvancedService($repository)->getAdvancedRelationElementsData([]));
    }

    private function createAdvancedService(RelatedElementRepositoryInterface $repository): RelationDataService
    {
        // The summary service decides view access; here the summary's "published" flag stands in for it.
        $elementDataService = $this->makeEmpty(ElementSummaryDataServiceInterface::class, [
            'getRelatedElementDataFromSummary' => static fn (array $summary) => new RelatedElementData(
                $summary['id'],
                $summary['type'],
                $summary['className'] ?? $summary['subtype'],
                $summary['fullpath'],
                $summary['published'],
                $summary['published']
            ),
        ]);

        return new RelationDataService(
            $elementDataService,
            $this->makeEmpty(PatchServiceInterface::class),
            $this->makeEmpty(ConcreteObjectResolverInterface::class),
            $repository
        );
    }

    private function makeAdvancedSummary(int $id, string $type, string $fullPath, bool $published): array
    {
        return [
            'id' => $id,
            'parentId' => 1,
            'type' => $type,
            'subtype' => $type === 'object' ? 'object' : 'image',
            'className' => $type === 'object' ? 'Product' : null,
            'fullpath' => $fullPath,
            'filename' => basename($fullPath),
            'published' => $published,
        ];
    }

    private function objectMetadata(int $objectId, array $data): ObjectMetadata
    {
        $metadata = new ObjectMetadata('items', ['theme']);
        $metadata->setObjectId($objectId);
        $metadata->setData($data);

        return $metadata;
    }

    private function elementMetadata(string $type, int $id): ElementMetadata
    {
        $metadata = new ElementMetadata('assets', []);
        $metadata->setElementTypeAndId($type, $id);

        return $metadata;
    }
}

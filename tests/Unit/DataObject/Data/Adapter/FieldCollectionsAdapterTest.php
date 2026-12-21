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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Loader\ImplementationLoader\ClassMapLoader;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * @internal
 *
 * Regression test for PEES-1279: a field collection sub-field value that is
 * legitimately falsy (e.g. a numeric field's value/default of 0) must not be
 * silently dropped by FieldCollectionsAdapter::processCollectionRaw(), and a
 * key that is genuinely absent must be distinguished from one explicitly
 * submitted as null (which the setter-adapter contract allows to clear a
 * field on non-patch saves).
 */
final class FieldCollectionsAdapterTest extends Unit
{
    private const string COLLECTION_KEY = 'peesTestCollection';

    private const string ELEMENT_NAME = 'quantity';

    private const string COLLECTION_FIELD = 'items';

    private const string ITEM_CLASS_PREFIX = 'Pimcore\\Model\\DataObject\\Fieldcollection\\Data\\';

    protected function _after(): void
    {
        RuntimeCache::getInstance()->offsetUnset('fieldcollection_' . self::COLLECTION_KEY);
    }

    /**
     * @throws Exception
     */
    public function testProcessCollectionRawKeepsZeroValue(): void
    {
        $result = $this->callProcessCollectionRaw([self::ELEMENT_NAME => 0], 0);

        $this->assertArrayHasKey(self::ELEMENT_NAME, $result);
        $this->assertSame(0, $result[self::ELEMENT_NAME]);
    }

    /**
     * @throws Exception
     */
    public function testProcessCollectionRawKeepsFalseValue(): void
    {
        $result = $this->callProcessCollectionRaw([self::ELEMENT_NAME => false], false);

        $this->assertArrayHasKey(self::ELEMENT_NAME, $result);
        $this->assertFalse($result[self::ELEMENT_NAME]);
    }

    /**
     * @throws Exception
     */
    public function testProcessCollectionRawKeepsEmptyStringValue(): void
    {
        $result = $this->callProcessCollectionRaw([self::ELEMENT_NAME => ''], '');

        $this->assertArrayHasKey(self::ELEMENT_NAME, $result);
        $this->assertSame('', $result[self::ELEMENT_NAME]);
    }

    /**
     * A key explicitly submitted as null must still reach the setter adapter
     * (which may use null to clear the field on a non-patch save) instead of
     * being conflated with a genuinely absent key.
     *
     * @throws Exception
     */
    public function testProcessCollectionRawPassesExplicitNullThrough(): void
    {
        $result = $this->callProcessCollectionRaw([self::ELEMENT_NAME => null], null);

        $this->assertArrayHasKey(self::ELEMENT_NAME, $result);
        $this->assertNull($result[self::ELEMENT_NAME]);
    }

    /**
     * A genuinely absent sub-field (no key in the submitted data at all) must
     * still be skipped, so the fix doesn't turn into "always include".
     *
     * @throws Exception
     */
    public function testProcessCollectionRawSkipsMissingValue(): void
    {
        $result = $this->callProcessCollectionRaw([]);

        $this->assertArrayNotHasKey(self::ELEMENT_NAME, $result);
    }

    /**
     * A collection item with no 'data' key at all must not be treated as
     * having every sub-field explicitly null.
     *
     * @throws Exception
     */
    public function testProcessCollectionRawSkipsWhenDataKeyMissing(): void
    {
        $result = $this->callProcessCollectionRaw(null);

        $this->assertArrayNotHasKey(self::ELEMENT_NAME, $result);
    }

    /**
     * pimcore/pimcore#6359: the core applies the default values of the fields to an item that was never stored.
     * Studio builds a fresh item for every sent item, so it has to hand the stored state over, or an emptied field
     * would get its default again on every save.
     *
     * @throws Exception
     */
    public function testItemSentWithItsIndexKeepsTheStoredStateAndAnAddedItemIsNew(): void
    {
        $items = $this->callGetDataForSetter(
            [$this->storedItem(true)],
            [
                ['type' => StoredStateFieldCollectionItem::TYPE, 'index' => 0, 'data' => []],
                ['type' => StoredStateFieldCollectionItem::TYPE, 'data' => []],
            ]
        );

        $this->assertCount(2, $items);
        $this->assertTrue($items[0]->isStored());
        $this->assertFalse($items[1]->isStored());
    }

    /**
     * Once the client sends an index, an item without one is new, also where it would match a stored item by its
     * position: it may replace a stored item that was removed.
     *
     * @throws Exception
     */
    public function testItemWithoutIndexIsNewWhenOtherItemsCarryOne(): void
    {
        $items = $this->callGetDataForSetter(
            [$this->storedItem(true), $this->storedItem(true, 'otherType')],
            [
                ['type' => StoredStateFieldCollectionItem::TYPE, 'index' => 0, 'data' => []],
                ['type' => 'otherType', 'data' => []],
            ]
        );

        $this->assertCount(2, $items);
        $this->assertTrue($items[0]->isStored());
        $this->assertFalse($items[1]->isStored());
    }

    /**
     * A client that sends no index at all keeps the stored state where the items match by position.
     *
     * @throws Exception
     */
    public function testItemsMatchedByPositionKeepTheStoredStateWhenNoIndexIsSent(): void
    {
        $items = $this->callGetDataForSetter(
            [$this->storedItem(true)],
            [['type' => StoredStateFieldCollectionItem::TYPE, 'data' => []]]
        );

        $this->assertCount(1, $items);
        $this->assertTrue($items[0]->isStored());
    }

    /**
     * An item of a draft that was never written to the database stays new until it is published.
     *
     * @throws Exception
     */
    public function testItemMatchedToAnItemThatWasNeverStoredStaysNew(): void
    {
        $items = $this->callGetDataForSetter(
            [$this->storedItem(false)],
            [['type' => StoredStateFieldCollectionItem::TYPE, 'index' => 0, 'data' => []]]
        );

        $this->assertCount(1, $items);
        $this->assertFalse($items[0]->isStored());
    }

    /**
     * @param StoredStateFieldCollectionItem[] $storedItems
     *
     * @throws Exception
     *
     * @return StoredStateFieldCollectionItem[]
     */
    private function callGetDataForSetter(array $storedItems, array $sentItems): array
    {
        $fieldDefinition = new Fieldcollections();
        $fieldDefinition->setName(self::COLLECTION_FIELD);

        $adapter = new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class, ['getByKey' => new FieldCollectionDefinition()]),
            new Factory([new ClassMapLoader([
                self::ITEM_CLASS_PREFIX . ucfirst(StoredStateFieldCollectionItem::TYPE) =>
                    StoredStateFieldCollectionItem::class,
                self::ITEM_CLASS_PREFIX . 'OtherType' => StoredStateFieldCollectionItem::class,
            ])]),
        );

        $collection = $adapter->getDataForSetter(
            $this->makeEmpty(Concrete::class, [
                'get' => new Fieldcollection($storedItems, self::COLLECTION_FIELD),
            ]),
            $fieldDefinition,
            self::COLLECTION_FIELD,
            [self::COLLECTION_FIELD => $sentItems],
            $this->makeEmpty(UserInterface::class),
        );

        $this->assertInstanceOf(Fieldcollection::class, $collection);
        $items = $collection->getItems();
        $this->assertContainsOnlyInstancesOf(StoredStateFieldCollectionItem::class, $items);

        return $items;
    }

    private function storedItem(
        bool $stored,
        string $type = StoredStateFieldCollectionItem::TYPE
    ): StoredStateFieldCollectionItem {
        $item = (new StoredStateFieldCollectionItem())->markStored($stored);
        // the stored item of another type, to tell the items apart without a second item class
        $typeProperty = new ReflectionProperty(AbstractData::class, 'type');
        $typeProperty->setValue($item, $type);

        return $item;
    }

    /**
     * @throws Exception
     */
    private function callProcessCollectionRaw(?array $blockElementData, mixed $adapterReturnValue = null): array
    {
        $subFieldDefinition = $this->makeEmpty(Data::class, [
            'getFieldType' => 'numeric',
        ]);

        $definition = new FieldCollectionDefinition();
        $definition->setKey(self::COLLECTION_KEY);
        $definition->addFieldDefinition(self::ELEMENT_NAME, $subFieldDefinition);

        RuntimeCache::set('fieldcollection_' . self::COLLECTION_KEY, $definition);

        $subAdapter = $this->makeEmpty(SetterDataInterface::class, [
            'getDataForSetter' => $adapterReturnValue,
        ]);

        $adapter = new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $subAdapter,
            ]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class, ['getByKey' => $definition]),
            new Factory(),
        );

        $method = new ReflectionMethod(FieldCollectionsAdapter::class, 'processCollectionRaw');
        $method->setAccessible(true);

        $collectionRaw = ['type' => self::COLLECTION_KEY];
        if ($blockElementData !== null) {
            $collectionRaw['data'] = $blockElementData;
        }

        return $method->invoke(
            $adapter,
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(UserInterface::class),
            $this->makeEmpty(Data::class),
            $collectionRaw,
            false,
            null,
        );
    }
}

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
use PHPUnit\Framework\Attributes\DataProvider;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\Element\ValidationException;
use Pimcore\Model\Factory;
use Pimcore\Model\Factory\FallbackBuilder;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use function class_alias;
use function class_exists;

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

    private const string STUB_TYPE = 'PeesAllowedTypeStub';

    protected function _before(): void
    {
        // the class a built item of the stub type has: the real classes live in the project's var/classes
        $class = 'Pimcore\\Model\\DataObject\\Fieldcollection\\Data\\' . self::STUB_TYPE;
        if (!class_exists($class, false)) {
            class_alias(FieldCollectionStubItem::class, $class);
        }
    }

    protected function _after(): void
    {
        RuntimeCache::getInstance()->offsetUnset('fieldcollection_' . self::COLLECTION_KEY);
        foreach (['NewsText', 'NewsLinks', self::STUB_TYPE] as $type) {
            RuntimeCache::getInstance()->offsetUnset('fieldcollection_' . $type);
        }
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
     * @return array<string, array{0: array<int, mixed>}>
     */
    public static function refusedItemsProvider(): array
    {
        return [
            'type outside the allowed types' => [[['type' => 'TaxEntry', 'data' => []]]],
            'unknown type' => [[['type' => 'DoesNotExist', 'data' => []]]],
            'type case differs' => [[['type' => 'newsText', 'data' => []]]],
            'one refused after an allowed type' => [[['type' => 'NewsText'], ['type' => 'TaxEntry']]],
            'no type' => [[['data' => []]]],
            'type is not a string' => [[['type' => ['NewsText']]]],
            'item is not an array' => [['NewsText']],
        ];
    }

    /**
     * The class of an item that is built is real, so a refused type does not reach the factory.
     *
     * @dataProvider refusedItemsProvider
     *
     * @throws Exception
     */
    #[DataProvider('refusedItemsProvider')]
    public function testTypeOutsideAllowedTypesIsRefusedBeforeTheItemIsBuilt(array $items): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('is not allowed in field: content');

        $this->makeAdapter()->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $this->makeFieldDefinition(['NewsText', 'NewsLinks']),
            'content',
            ['content' => $items],
            $this->makeEmpty(UserInterface::class),
        );
    }

    /**
     * @throws Exception
     */
    public function testEmptyAllowedTypesRefuseEveryType(): void
    {
        $this->expectException(ValidationException::class);

        $this->makeAdapter()->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $this->makeFieldDefinition([]),
            'content',
            ['content' => [['type' => 'NewsText', 'data' => []]]],
            $this->makeEmpty(UserInterface::class),
        );
    }

    /**
     * @throws Exception
     */
    public function testAllowedTypeIsBuilt(): void
    {
        $result = $this->makeAdapter()->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $this->makeFieldDefinition([self::STUB_TYPE, 'NewsLinks']),
            'content',
            ['content' => [['type' => self::STUB_TYPE, 'data' => []]]],
            $this->makeEmpty(UserInterface::class),
        );

        $this->assertInstanceOf(Fieldcollection::class, $result);
        $this->assertCount(1, $result->getItems());
        $this->assertInstanceOf(FieldCollectionStubItem::class, $result->getItems()[0]);
    }

    /**
     * @throws Exception
     */
    public function testNoSentItemsIsNotRefused(): void
    {
        $result = $this->makeAdapter()->getDataForSetter(
            $this->makeEmpty(Concrete::class),
            $this->makeFieldDefinition([]),
            'content',
            ['content' => []],
            $this->makeEmpty(UserInterface::class),
        );

        $this->assertInstanceOf(Fieldcollection::class, $result);
        $this->assertSame([], $result->getItems());
    }

    private function makeAdapter(): FieldCollectionsAdapter
    {
        $factory = new Factory();
        $factory->addLoader(new FallbackBuilder());

        return new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class, ['getByKey' => new FieldCollectionDefinition()]),
            $factory,
        );
    }

    /**
     * @param string[] $allowedTypes
     */
    private function makeFieldDefinition(array $allowedTypes): Fieldcollections
    {
        // setAllowedTypes() drops a type that has no definition
        foreach ($allowedTypes as $allowedType) {
            $definition = new FieldCollectionDefinition();
            $definition->setKey($allowedType);
            RuntimeCache::set('fieldcollection_' . $allowedType, $definition);
        }

        $fieldDefinition = new Fieldcollections();
        $fieldDefinition->setName('content');
        $fieldDefinition->setAllowedTypes($allowedTypes);

        return $fieldDefinition;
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

/**
 * @internal
 */
final class FieldCollectionStubItem extends AbstractData
{
}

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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface as FcResolver;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface as BrickResolver;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ObjectBricksAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as CollectionItem;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData;
use Pimcore\Model\DataObject\Objectbrick\Definition as BrickDefinition;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;
use ReflectionMethod;

/**
 * @internal
 *
 * Read-only (noteditable) child fields inside field collections and object bricks are ignored on write.
 */
final class NoteditableNestedAdaptersTest extends Unit
{
    private const string KEY = 'noteditableTestCollection';

    protected function _after(): void
    {
        RuntimeCache::getInstance()->offsetUnset('fieldcollection_' . self::KEY);
    }

    public function testFieldCollectionIgnoresNoteditableChild(): void
    {
        $definition = new FieldCollectionDefinition();
        $definition->setKey(self::KEY);
        $definition->addFieldDefinition('locked', $this->field(true, 'locked'));
        $definition->addFieldDefinition('free', $this->field(false, 'free'));
        RuntimeCache::set('fieldcollection_' . self::KEY, $definition);

        $adapter = new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $this->setter()]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(FcResolver::class),
            new Factory(),
        );

        $method = new ReflectionMethod(FieldCollectionsAdapter::class, 'processCollectionRaw');
        $result = $method->invoke(
            $adapter,
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(UserInterface::class),
            $this->makeEmpty(Data::class),
            ['type' => self::KEY, 'data' => ['locked' => 'x', 'free' => 'y']],
            false,
            null,
        );

        $this->assertArrayNotHasKey('locked', $result);
        $this->assertSame('written', $result['free']);
    }

    public function testFieldCollectionKeepsStoredNoteditableChildWhenOmittedFromPayload(): void
    {
        $definition = new FieldCollectionDefinition();
        $definition->setKey(self::KEY);
        $definition->addFieldDefinition('locked', $this->field(true, 'locked'));
        $definition->addFieldDefinition('free', $this->field(false, 'free'));
        RuntimeCache::set('fieldcollection_' . self::KEY, $definition);

        $existingItem = $this->makeEmpty(CollectionItem::class, [
            'getIndex' => 0,
            'getType' => self::KEY,
            'get' => 'stored',
        ]);
        $newItem = $this->makeEmpty(CollectionItem::class, ['getIndex' => 0, 'getType' => self::KEY]);
        $collection = $this->makeEmpty(Fieldcollection::class, ['get' => $existingItem]);
        $element = $this->makeEmpty(Concrete::class, ['getValueForFieldName' => $collection]);
        $fieldDefinition = $this->makeEmpty(Data::class, ['getName' => 'items']);

        $adapter = new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $this->setter()]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(FcResolver::class),
            new Factory(),
        );

        $method = new ReflectionMethod(FieldCollectionsAdapter::class, 'processCollectionRaw');
        $result = $method->invoke(
            $adapter,
            $element,
            $this->makeEmpty(UserInterface::class),
            $fieldDefinition,
            ['type' => self::KEY, 'data' => ['free' => 'y']],
            true,
            new FieldContextData($newItem, null),
        );

        $this->assertSame('stored', $result['locked']);
        $this->assertSame('written', $result['free']);
    }

    public function testObjectBrickIgnoresNoteditableChild(): void
    {
        $definition = $this->makeEmpty(BrickDefinition::class, [
            'getFieldDefinitions' => ['locked' => $this->field(true, 'locked'), 'free' => $this->field(false, 'free')],
        ]);

        $adapter = new ObjectBricksAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $this->setter()]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(BrickResolver::class),
            $this->makeEmpty(InheritanceServiceInterface::class),
        );

        $method = new ReflectionMethod(ObjectBricksAdapter::class, 'getCollectionData');
        $result = $method->invoke(
            $adapter,
            $definition,
            ['locked' => 'x', 'free' => 'y'],
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(UserInterface::class),
            $this->makeEmpty(AbstractData::class),
            false,
        );

        $this->assertArrayNotHasKey('locked', $result);
        $this->assertSame('written', $result['free']);
    }

    private function field(bool $noteditable, string $name): Data
    {
        return $this->makeEmpty(Data::class, [
            'getFieldType' => 'input',
            'getName' => $name,
            'getNoteditable' => $noteditable,
        ]);
    }

    private function setter(): SetterDataInterface
    {
        return $this->makeEmpty(SetterDataInterface::class, ['getDataForSetter' => 'written']);
    }
}

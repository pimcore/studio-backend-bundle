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
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as CollectionItem;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\UserInterface;

/**
 * @internal
 *
 * Read-only (noteditable) localized children inside a field collection item keep their stored values.
 */
final class LocalizedFieldsAdapterNoteditableTest extends Unit
{
    public function testStoredNoteditableLocalizedValueIsKeptInFieldCollectionItem(): void
    {
        $existingLocalized = new Localizedfield();
        $existingLocalized->setItems(['en' => ['locked' => 'stored']]);

        $existingItem = $this->makeEmpty(CollectionItem::class, [
            'getIndex' => 0,
            'getType' => 'testType',
            'get' => $existingLocalized,
        ]);
        $newItem = $this->makeEmpty(CollectionItem::class, [
            'getIndex' => 0,
            'getType' => 'testType',
            'getFieldname' => 'items',
            'get' => new Localizedfield(),
        ]);
        $collection = $this->makeEmpty(Fieldcollection::class, ['get' => $existingItem]);
        $element = $this->makeEmpty(Concrete::class, ['getValueForFieldName' => $collection, 'getClass' => new ClassDefinition()]);

        $child = $this->makeEmpty(Data::class, [
            'getFieldType' => 'input',
            'getName' => 'locked',
            'getNoteditable' => true,
        ]);
        $definition = $this->makeEmpty(Localizedfields::class, ['getFieldDefinition' => $child]);

        $adapter = new LocalizedFieldsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(ToolResolverInterface::class),
        );

        $result = $adapter->getDataForSetter(
            $element,
            $definition,
            'localizedfields',
            ['localizedfields' => ['locked' => ['en' => 'changed']]],
            $this->makeEmpty(UserInterface::class, ['isAdmin' => true]),
            new FieldContextData($newItem, null),
            false,
        );

        $this->assertSame('stored', $result->getItems()['en']['locked'] ?? null);
    }
}

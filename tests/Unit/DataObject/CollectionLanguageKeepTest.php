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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Loader\ImplementationLoader\LoaderInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as FieldCollectionItem;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;
use ReflectionClass;
use function defined;
use function lcfirst;
use function strrchr;
use function substr;

/**
 * A collection save builds each item fresh; the fresh item starts from the stored item's localized fields, so
 * the languages the user may not edit (here: all but "en") are kept instead of being dropped.
 *
 * @internal
 */
final class CollectionLanguageKeepTest extends Unit
{
    private const array ALLOWED_TYPES = ['nested', 'other'];

    private Input $title;

    private Localizedfields $localizedDefinition;

    protected function setUp(): void
    {
        $this->title = (new Input())->setName('title');
        $this->localizedDefinition = $this->makeEmpty(Localizedfields::class, [
            'getName' => 'localizedfields',
            'getFieldType' => 'localizedfields',
            'getFieldDefinition' => $this->title,
            'getFieldDefinitions' => ['title' => $this->title],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::ALLOWED_TYPES as $type) {
            RuntimeCache::getInstance()->offsetUnset('fieldcollection_' . $type);
        }
        parent::tearDown();
    }

    private function makeFieldDefinition(): Fieldcollections
    {
        // setAllowedTypes() drops a type that has no definition
        foreach (self::ALLOWED_TYPES as $type) {
            $definition = new FieldCollectionDefinition();
            $definition->setKey($type);
            RuntimeCache::set('fieldcollection_' . $type, $definition);
        }

        return (new Fieldcollections())->setName('items')->setAllowedTypes(self::ALLOWED_TYPES);
    }

    public function testAC4TheAdapterExposesTheKeepItemLanguagesMarker(): void
    {
        $this->assertTrue(defined(FieldCollectionsAdapter::class . '::KEEPS_ITEM_LANGUAGES'));
        $this->assertTrue(FieldCollectionsAdapter::KEEPS_ITEM_LANGUAGES);
    }

    /**
     * @throws Exception
     */
    public function testAC1ALanguageSubsetSaveKeepsTheStoredValuesOfTheOtherLanguages(): void
    {
        $stored = $this->makeItem(
            'nested',
            $this->makeElement(),
            ['en' => ['title' => 'Old'], 'de' => ['title' => 'Titel']]
        );

        $items = $this->save($this->makeElement([$stored]), [['type' => 'nested', 'en' => 'New', 'de' => 'Hack']]);

        $localizedField = $items[0]->getLocalizedfields();
        $this->assertSame('Titel', $localizedField->getItems()['de']['title']);
        // the collection rewrites its items on save, the kept languages must be part of that write
        $this->assertTrue($localizedField->isFieldDirty('_self'));
        $this->assertNotSame($stored->getLocalizedfields(), $localizedField);
        $this->assertSame(
            ['en' => ['title' => 'Old'], 'de' => ['title' => 'Titel']],
            $stored->getLocalizedfields()->getItems()
        );
    }

    /**
     * @throws Exception
     */
    public function testAC2AValueInAnEditableLanguageIsWritten(): void
    {
        $stored = $this->makeItem(
            'nested',
            $this->makeElement(),
            ['en' => ['title' => 'Old'], 'de' => ['title' => 'Titel']]
        );

        $items = $this->save($this->makeElement([$stored]), [['type' => 'nested', 'en' => 'New']]);

        $this->assertSame(
            ['en' => ['title' => 'New'], 'de' => ['title' => 'Titel']],
            $items[0]->getLocalizedfields()->getItems()
        );
    }

    /**
     * @throws Exception
     */
    public function testAC3UnchangedCountAndTypesKeepTheHiddenLanguagesPerItem(): void
    {
        $element = $this->makeElement();
        $first = $this->makeItem('nested', $element, ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]);
        $second = $this->makeItem('other', $element, ['en' => ['title' => 'Two'], 'de' => ['title' => 'Zwei']]);

        $items = $this->save(
            $this->makeElement([$first, $second]),
            [['type' => 'nested', 'en' => 'First'], ['type' => 'other', 'en' => 'Second']]
        );

        $this->assertSame(
            ['en' => ['title' => 'First'], 'de' => ['title' => 'Eins']],
            $items[0]->getLocalizedfields()->getItems()
        );
        $this->assertSame(
            ['en' => ['title' => 'Second'], 'de' => ['title' => 'Zwei']],
            $items[1]->getLocalizedfields()->getItems()
        );
    }

    /**
     * @throws Exception
     */
    public function testAC3AnInsertedItemKeepsNoLanguageOfAnotherItem(): void
    {
        $stored = $this->makeItem(
            'nested',
            $this->makeElement(),
            ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]
        );

        $items = $this->save(
            $this->makeElement([$stored]),
            [['type' => 'nested', 'en' => 'Inserted'], ['type' => 'nested', 'en' => 'One']]
        );

        $this->assertSame(['en' => ['title' => 'Inserted']], $items[0]->getLocalizedfields()->getItems());
        $this->assertSame(['en' => ['title' => 'One']], $items[1]->getLocalizedfields()->getItems());
    }

    /**
     * @throws Exception
     */
    public function testAC3ADeletedItemsLanguagesDoNotOutliveIt(): void
    {
        $element = $this->makeElement();
        $first = $this->makeItem('nested', $element, ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]);
        $second = $this->makeItem('nested', $element, ['en' => ['title' => 'Two'], 'de' => ['title' => 'Zwei']]);

        // the first item is deleted, the remaining one moves to position 0
        $items = $this->save($this->makeElement([$first, $second]), [['type' => 'nested', 'en' => 'Two']]);

        $this->assertCount(1, $items);
        $this->assertSame(['en' => ['title' => 'Two']], $items[0]->getLocalizedfields()->getItems());
    }

    /**
     * @throws Exception
     */
    public function testAC3AChangedTypeOrderKeepsNoLanguage(): void
    {
        $element = $this->makeElement();
        $first = $this->makeItem('nested', $element, ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]);
        $second = $this->makeItem('other', $element, ['en' => ['title' => 'Two'], 'de' => ['title' => 'Zwei']]);

        $items = $this->save(
            $this->makeElement([$first, $second]),
            [['type' => 'other', 'en' => 'Two'], ['type' => 'nested', 'en' => 'One']]
        );

        $this->assertSame(['en' => ['title' => 'Two']], $items[0]->getLocalizedfields()->getItems());
        $this->assertSame(['en' => ['title' => 'One']], $items[1]->getLocalizedfields()->getItems());
    }

    /**
     * @throws Exception
     */
    public function testAC5ANewItemWritesOnlyTheSentEditableLanguages(): void
    {
        $items = $this->save($this->makeElement(), [['type' => 'nested', 'en' => 'New', 'de' => 'Hack']]);

        $this->assertSame(['en' => ['title' => 'New']], $items[0]->getLocalizedfields()->getItems());
    }

    /**
     * @param array<int, array{type: string, en?: string, de?: string}> $sentItems
     *
     * @return FieldCollectionItem[]
     *
     * @throws Exception
     */
    private function save(Concrete $element, array $sentItems): array
    {
        $data = [];
        foreach ($sentItems as $sentItem) {
            $type = $sentItem['type'];
            unset($sentItem['type']);
            $data[] = ['type' => $type, 'data' => ['localizedfields' => ['title' => $sentItem]]];
        }

        $result = $this->createCollectionAdapter()->getDataForSetter(
            $element,
            $this->makeFieldDefinition(),
            'items',
            ['items' => $data],
            $this->makeEmpty(UserInterface::class, ['isAdmin' => false])
        );

        return $result->getItems();
    }

    private function createCollectionAdapter(): FieldCollectionsAdapter
    {
        $loader = new class($this) implements LoaderInterface {
            public function __construct(private readonly CollectionLanguageKeepTest $test)
            {
            }

            public function supports(string $name): bool
            {
                return true;
            }

            public function build(string $name, array $params = []): mixed
            {
                return $this->test->makeItem(lcfirst(substr(strrchr($name, '\\'), 1)));
            }
        };

        return new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $this->createLocalizedAdapter()]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class, [
                'getByKey' => $this->makeEmpty(FieldCollectionDefinition::class, [
                    'getFieldDefinitions' => ['localizedfields' => $this->localizedDefinition],
                    'getFieldDefinition' => $this->localizedDefinition,
                ]),
            ]),
            new Factory([$loader]),
        );
    }

    private function createLocalizedAdapter(): LocalizedFieldsAdapter
    {
        $titleAdapter = $this->makeEmpty(SetterDataInterface::class, [
            'getDataForSetter' => static fn (Concrete $element, Data $fd, string $key, array $data) => $data[$key],
        ]);

        return new LocalizedFieldsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $titleAdapter]),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class, ['getUserAllowedLanguages' => ['en']]),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']])
        );
    }

    /**
     * @param FieldCollectionItem[]|null $storedItems null: the element has no collection stored yet
     */
    private function makeElement(?array $storedItems = null): Concrete
    {
        $class = (new ReflectionClass(ClassDefinition::class))->newInstanceWithoutConstructor();
        $class->setFieldDefinitions(['localizedfields' => $this->localizedDefinition]);

        return $this->makeEmpty(Concrete::class, [
            'getId' => 1,
            'getClass' => $class,
            'get' => $storedItems === null
                ? null
                : $this->makeEmpty(Fieldcollection::class, ['getItems' => $storedItems]),
        ]);
    }

    /**
     * @internal used by the model factory's loader, too
     */
    public function makeItem(string $type, ?Concrete $element = null, ?array $languages = null): FieldCollectionItem
    {
        $item = new class($type) extends FieldCollectionItem {
            protected string $type;

            protected ?Localizedfield $localizedfields = null;

            public function __construct(string $type)
            {
                $this->type = $type;
            }

            public function getLocalizedfields(): Localizedfield
            {
                return $this->localizedfields ??= new Localizedfield();
            }

            public function setLocalizedfields(?Localizedfield $localizedfields): static
            {
                $this->localizedfields = $localizedfields;

                return $this;
            }
        };

        if ($languages !== null) {
            $localizedField = new Localizedfield($languages);
            $localizedField->setObject($element);
            $item->setLocalizedfields($localizedField);
            $item->setObject($element);
        }

        return $item;
    }
}

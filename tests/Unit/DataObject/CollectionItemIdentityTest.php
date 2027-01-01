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
use function array_column;
use function lcfirst;
use function strrchr;
use function substr;

/**
 * A collection save matches the sent items to the stored ones by the index normalize() hands out, so reordered
 * items of the same type keep their own hidden languages (here: all but "en"); without an index, items are
 * matched by position only while no type occurs twice.
 *
 * @internal
 */
final class CollectionItemIdentityTest extends Unit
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

    /**
     * @throws Exception
     */
    public function testAC2NormalizeReturnsTheStoredIndexOfEachItem(): void
    {
        $element = $this->makeElement();
        $collection = $this->makeEmpty(Fieldcollection::class, ['getItems' => [
            $this->makeItem('nested', $element, ['en' => ['title' => 'One']]),
            $this->makeItem('nested', $element, ['en' => ['title' => 'Two']]),
        ]]);

        $result = $this->createCollectionAdapter()->normalize($collection, new Fieldcollections());

        $this->assertSame([0, 1], array_column($result, 'index'));
        $this->assertSame(['nested', 'nested'], array_column($result, 'type'));
    }

    /**
     * @throws Exception
     */
    public function testAC2ReorderedItemsOfTheSameTypeSentWithTheirIndexKeepTheirOwnLanguages(): void
    {
        $element = $this->makeElement();
        $first = $this->makeItem('nested', $element, ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]);
        $second = $this->makeItem('nested', $element, ['en' => ['title' => 'Two'], 'de' => ['title' => 'Zwei']]);

        $items = $this->save(
            $this->makeElement([$first, $second]),
            [['type' => 'nested', 'index' => 1, 'en' => 'Second'], ['type' => 'nested', 'index' => 0, 'en' => 'First']]
        );

        $this->assertSame(
            ['en' => ['title' => 'Second'], 'de' => ['title' => 'Zwei']],
            $items[0]->getLocalizedfields()->getItems()
        );
        $this->assertSame(
            ['en' => ['title' => 'First'], 'de' => ['title' => 'Eins']],
            $items[1]->getLocalizedfields()->getItems()
        );
    }

    /**
     * @throws Exception
     */
    public function testAC2AnIndexSentTwiceKeepsTheLanguagesForTheFirstItemOnly(): void
    {
        $stored = $this->makeItem(
            'nested',
            $this->makeElement(),
            ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]
        );

        $items = $this->save(
            $this->makeElement([$stored]),
            [['type' => 'nested', 'index' => 0, 'en' => 'One'], ['type' => 'nested', 'index' => 0, 'en' => 'Copy']]
        );

        $this->assertSame(
            ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']],
            $items[0]->getLocalizedfields()->getItems()
        );
        $this->assertSame(['en' => ['title' => 'Copy']], $items[1]->getLocalizedfields()->getItems());
    }

    /**
     * @throws Exception
     */
    public function testAC2AnIndexOfAnotherTypeKeepsNoLanguage(): void
    {
        $stored = $this->makeItem(
            'other',
            $this->makeElement(),
            ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]
        );

        $items = $this->save($this->makeElement([$stored]), [['type' => 'nested', 'index' => 0, 'en' => 'New']]);

        $this->assertSame(['en' => ['title' => 'New']], $items[0]->getLocalizedfields()->getItems());
    }

    /**
     * @throws Exception
     */
    public function testAC3ItemsWithoutIndexAndATypeTwiceKeepNoLanguageByPosition(): void
    {
        $element = $this->makeElement();
        $first = $this->makeItem('nested', $element, ['en' => ['title' => 'One'], 'de' => ['title' => 'Eins']]);
        $second = $this->makeItem('nested', $element, ['en' => ['title' => 'Two'], 'de' => ['title' => 'Zwei']]);

        // possibly reordered: without an index nothing tells the two items apart
        $items = $this->save(
            $this->makeElement([$first, $second]),
            [['type' => 'nested', 'en' => 'Second'], ['type' => 'nested', 'en' => 'First']]
        );

        $this->assertSame(['en' => ['title' => 'Second']], $items[0]->getLocalizedfields()->getItems());
        $this->assertSame(['en' => ['title' => 'First']], $items[1]->getLocalizedfields()->getItems());
    }

    /**
     * @param array<int, array{type: string, index?: int, en?: string, de?: string}> $sentItems
     *
     * @return FieldCollectionItem[]
     *
     * @throws Exception
     */
    private function save(Concrete $element, array $sentItems): array
    {
        $data = [];
        foreach ($sentItems as $sentItem) {
            $item = ['type' => $sentItem['type']];
            if (isset($sentItem['index'])) {
                $item['index'] = $sentItem['index'];
            }
            unset($sentItem['type'], $sentItem['index']);
            $data[] = [...$item, 'data' => ['localizedfields' => ['title' => $sentItem]]];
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
            public function __construct(private readonly CollectionItemIdentityTest $test)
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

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

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\FieldCollection\DefinitionResolverInterface as CollectionDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface as BrickDefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\BlockAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\FieldCollectionsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ObjectBricksAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Block;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\BlockElement;
use Pimcore\Model\DataObject\Fieldcollection;
use Pimcore\Model\DataObject\Fieldcollection\Data\AbstractData as FieldCollectionItem;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\DataObject\Objectbrick;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData as BrickItem;
use Pimcore\Model\DataObject\Objectbrick\Definition as BrickDefinition;
use Pimcore\Model\Factory;
use Pimcore\Model\UserInterface;

/**
 * A caller without a Studio session (e.g. the portal) passes the user in the context; the containers
 * (object bricks, field collections, blocks) carry it into their nested localized fields.
 *
 * @internal
 */
final class NestedReadUserTest extends Unit
{
    private ?UserInterface $languageUser = null;

    public function testAC1TheAdapterExposesTheNestedReadUserMarker(): void
    {
        $this->assertTrue(defined(ObjectBricksAdapter::class . '::PORTAL_NESTED_READ_USER'));
        $this->assertTrue(ObjectBricksAdapter::PORTAL_NESTED_READ_USER);
    }

    /**
     * @throws Exception
     */
    public function testAC2BrickReadsItsNestedLocalizedFieldWithTheUserOfTheContext(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $localizedAdapter = $this->createLocalizedAdapter(Expected::never());
        $contexts = [];
        $dataService = $this->makeEmpty(DataServiceInterface::class, [
            'getDetailValue' => function (
                Concrete $object,
                mixed $value,
                Data $fd,
                ?FieldContextData $context = null
            ) use ($localizedAdapter, &$contexts): mixed {
                $contexts[] = $context;

                return $localizedAdapter->getDetailData($object, $value, $fd, $context);
            },
        ]);
        $brick = $this->makeEmpty(BrickItem::class, ['get' => $this->makeLocalizedField()]);
        $adapter = new ObjectBricksAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $dataService,
            $this->makeEmpty(BrickDefinitionResolverInterface::class, [
                'getByKey' => $this->makeEmpty(BrickDefinition::class, [
                    'getFieldDefinitions' => ['localizedfields' => $this->makeLocalizedDefinition()],
                ]),
            ]),
            $this->makeEmpty(InheritanceServiceInterface::class),
        );

        $result = $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(Objectbrick::class, ['getAllowedBrickTypes' => ['nested'], 'get' => $brick]),
            new Objectbricks(),
            new FieldContextData(user: $user)
        );

        $this->assertSame($user, $this->languageUser);
        $this->assertSame($user, $contexts[0]->getUser());
        $this->assertSame($brick, $contexts[0]->getContextObject());
        $this->assertSame(['title' => ['en' => 'Title']], $result['nested']['localizedfields']);
    }

    /**
     * @throws Exception
     */
    public function testAC3FieldCollectionReadsItsNestedLocalizedFieldWithTheUserOfTheContext(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createCollectionAdapter($this->createLocalizedAdapter(Expected::never()));

        $result = $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeCollection(),
            new Fieldcollections(),
            new FieldContextData(user: $user)
        );

        $this->assertSame($user, $this->languageUser);
        $this->assertSame(
            [['type' => 'nested', 'data' => ['localizedfields' => ['title' => ['en' => 'Title']]]]],
            $result
        );
    }

    /**
     * @throws Exception
     */
    public function testAC3BlockReadsItsNestedLocalizedFieldWithTheUserOfTheContext(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createBlockAdapter($this->createLocalizedAdapter(Expected::never()));

        $result = $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeBlockValue(),
            $this->makeBlockDefinition(),
            new FieldContextData(user: $user)
        );

        $this->assertSame($user, $this->languageUser);
        $this->assertSame([['localizedfields' => ['title' => ['en' => 'Title']]]], $result);
    }

    /**
     * @throws Exception
     */
    public function testAC4BrickWithoutAUserReadsWithTheCurrentUserAsBefore(): void
    {
        $contexts = [];
        $dataService = $this->makeEmpty(DataServiceInterface::class, [
            'getDetailValue' => function (
                Concrete $object,
                mixed $value,
                Data $fd,
                ?FieldContextData $context = null
            ) use (&$contexts): string {
                $contexts[] = $context;

                return 'detail';
            },
        ]);
        $brick = $this->makeEmpty(BrickItem::class, ['get' => 'value']);
        $adapter = new ObjectBricksAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $dataService,
            $this->makeEmpty(BrickDefinitionResolverInterface::class, [
                'getByKey' => $this->makeEmpty(BrickDefinition::class, [
                    'getFieldDefinitions' => ['name' => (new Input())->setName('name')],
                ]),
            ]),
            $this->makeEmpty(InheritanceServiceInterface::class),
        );

        $result = $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeEmpty(Objectbrick::class, ['getAllowedBrickTypes' => ['nested'], 'get' => $brick]),
            new Objectbricks()
        );

        $this->assertSame(['nested' => ['name' => 'detail']], $result);
        $this->assertNull($contexts[0]->getUser());
        $this->assertSame($brick, $contexts[0]->getContextObject());
    }

    /**
     * @throws Exception
     */
    public function testAC4FieldCollectionAndBlockWithoutAUserReadAsTheirNormalizedValue(): void
    {
        $collectionAdapter = $this->createCollectionAdapter($this->createLocalizedAdapter(Expected::never()));
        $collection = $this->makeCollection();
        $blockAdapter = $this->createBlockAdapter($this->createLocalizedAdapter(Expected::never()));
        $block = $this->makeBlockValue();
        $blockDefinition = $this->makeBlockDefinition();

        $this->assertSame(
            $collectionAdapter->normalize($collection, new Fieldcollections()),
            $collectionAdapter->getDetailData($this->makeEmpty(Concrete::class), $collection, new Fieldcollections())
        );
        $this->assertSame(
            [['type' => 'nested', 'data' => ['localizedfields' => 'normalized']]],
            $collectionAdapter->getDetailData($this->makeEmpty(Concrete::class), $collection, new Fieldcollections())
        );
        $this->assertSame(
            [['localizedfields' => 'normalized']],
            $blockAdapter->getDetailData(
                $this->makeEmpty(Concrete::class),
                $block,
                $blockDefinition,
                new FieldContextData()
            )
        );
        $this->assertNull($this->languageUser);
    }

    private function createCollectionAdapter(LocalizedFieldsAdapter $localizedAdapter): FieldCollectionsAdapter
    {
        return new FieldCollectionsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $localizedAdapter]),
            $this->makeEmpty(DataServiceInterface::class, ['getNormalizedValue' => 'normalized']),
            $this->makeEmpty(CollectionDefinitionResolverInterface::class, [
                'getByKey' => $this->makeEmpty(FieldCollectionDefinition::class, [
                    'getFieldDefinitions' => ['localizedfields' => $this->makeLocalizedDefinition()],
                ]),
            ]),
            new Factory(),
        );
    }

    private function createBlockAdapter(LocalizedFieldsAdapter $localizedAdapter): BlockAdapter
    {
        return new BlockAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class, ['tryDataAdapter' => $localizedAdapter]),
            $this->makeEmpty(DataServiceInterface::class, ['getNormalizedValue' => 'normalized']),
        );
    }

    private function createLocalizedAdapter(mixed $getCurrentUser): LocalizedFieldsAdapter
    {
        return new LocalizedFieldsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class, [
                'getNormalizedValue' => fn (mixed $value) => $value,
                'getDetailValue' => fn (Concrete $object, mixed $value) => $value,
            ]),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguages' => function (Concrete $object, UserInterface $user): array {
                    $this->languageUser = $user;

                    return ['en'];
                },
            ]),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $getCurrentUser]),
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']])
        );
    }

    private function makeCollection(): Fieldcollection
    {
        $item = new class() extends FieldCollectionItem {
            public ?Localizedfield $localizedfields = null;

            protected string $type = 'nested';

            public function getLocalizedfields(): ?Localizedfield
            {
                return $this->localizedfields;
            }
        };
        $item->localizedfields = $this->makeLocalizedField();

        return $this->makeEmpty(Fieldcollection::class, ['getItems' => [$item]]);
    }

    private function makeBlockValue(): array
    {
        return [['localizedfields' => new BlockElement('localizedfields', 'localizedfields', $this->makeLocalizedField())]];
    }

    private function makeBlockDefinition(): Block
    {
        return $this->makeEmpty(Block::class, [
            'getFieldDefinitions' => ['localizedfields' => $this->makeLocalizedDefinition()],
        ]);
    }

    private function makeLocalizedDefinition(): Localizedfields
    {
        return $this->makeEmpty(Localizedfields::class, [
            'getName' => 'localizedfields',
            'getFieldType' => 'localizedfields',
            'normalize' => ['en' => ['title' => 'Title'], 'de' => ['title' => 'Titel']],
            'getChildren' => [$this->makeEmpty(Input::class, ['getName' => 'title'])],
        ]);
    }

    private function makeLocalizedField(): Localizedfield
    {
        $class = new ClassDefinition();
        $class->setFieldDefinitions(['localizedfields' => $this->makeEmpty(Localizedfields::class, [
            'getFieldDefinition' => $this->makeEmpty(Input::class, ['getName' => 'title']),
            'getFieldDefinitions' => [],
        ])]);
        $localizedField = new Localizedfield(['en' => ['title' => 'Title'], 'de' => ['title' => 'Titel']]);
        $localizedField->setObject($this->makeEmpty(Concrete::class, ['getClass' => $class]));

        return $localizedField;
    }
}

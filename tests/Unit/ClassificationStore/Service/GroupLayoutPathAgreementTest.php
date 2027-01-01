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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\GroupConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\GroupHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\GroupLayoutHydrator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\MappedParameter\LayoutParameter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\GroupConfigRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\GroupLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\KeyLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ActiveGroupTitleEnricher;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\GroupService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyGroupLayoutService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LayoutObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ProvidedOptionNarrower;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SubGroupLayoutResolver;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_flip;
use function array_intersect_key;
use function array_map;
use function array_values;
use function json_encode;
use function sprintf;

/**
 * A group is laid out the same whether it was already assigned when the object opened - the object
 * layout, which core builds and this bundle enriches in place - or was added through "Add group",
 * which the classification store layout endpoint serves. Core's payload carries the group, its keys
 * and their definitions and nothing else, so everything the editor renders sub group sections and
 * variant editors from is added here; a divergence fails rather than being noticed in the editor
 * once a group has been deleted and added back.
 *
 * @internal
 */
final class GroupLayoutPathAgreementTest extends Unit
{
    use LabelResolverMockTrait;

    private const int GROUP_ID = 3;

    private const int STORE_ID = 7;

    private const string FIELD_NAME = 'classificationStore';

    private const string GROUP_NAME = 'Technical';

    private const string GROUP_TITLE_DE = 'Technische Daten';

    private const string LANGUAGE = 'de';

    private const string DEFAULT_LANGUAGE = 'en';

    private const string SUB_GROUP_A = '01JBQ8X9Z0ABCDEFGHJKMNPQRS';

    private const string SUB_GROUP_B = '01JBQ8X9Z0ABCDEFGHJKMNPQRT';

    private const int SUB_GROUP_ID = 21;

    private const string SUB_GROUP_NAME = 'Dimensions';

    private const string SUB_GROUP_TITLE_DE = 'Abmessungen';

    private const int TAGGED_KEY_ID = 11;

    private const string KEY_TITLE_DE = 'Gewicht';

    /** What the enriched payload has to say about a key, beside the title and the definition. */
    private const array KEY_MEMBERS = [
        'subGroup',
        'variants',
        'defaultVariant',
        'defaultVariantLabel',
        'titleTranslated',
        'descriptionTranslated',
        'tooltipTranslated',
    ];

    private const array MULTI_VALUE_DEFINITION = [
        'fieldtype' => MultiValueServiceResolver::MULTI_VALUE_TYPE,
        'variants' => [['name' => 'metric', 'label' => 'Metric'], 'imperial'],
        'unqualifiedValue' => false,
        'unqualifiedValueLabel' => 'Standard',
    ];

    private const string INPUT_TYPE = 'input';

    private const array INPUT_DEFINITION = ['fieldtype' => self::INPUT_TYPE];

    /**
     * @throws Exception
     */
    public function testBothPathsPublishTheSameSubGroupsForTheGroup(): void
    {
        [$groupLayout, $fieldDefinition] = $this->layoutFromBothPaths($this->createTaggedRelations());

        // two identifiers are carried, and the one the vocabulary does not know is left out by both
        $this->assertCount(1, $groupLayout->getSubGroups());
        $this->assertSame(self::SUB_GROUP_A, $groupLayout->getSubGroups()[0]->getIdentifier());
        $this->assertEquals($groupLayout->getSubGroups(), $this->enrichedGroup($fieldDefinition)['subGroups']);
    }

    /**
     * @throws Exception
     */
    public function testBothPathsPublishTheSameSubGroupAndQualifiersForEveryKey(): void
    {
        [$groupLayout, $fieldDefinition] = $this->layoutFromBothPaths($this->createTaggedRelations());

        $published = $this->membersOfLayout($groupLayout);

        // the fixture declares something on every member, so an empty answer cannot pass this
        $this->assertSame(self::SUB_GROUP_A, $published[0]['subGroup']);
        $this->assertFalse($published[0]['defaultVariant']);
        $this->assertNotEmpty($published[0]['variants']);
        $this->assertSame('Standard', $published[0]['defaultVariantLabel']);

        $this->assertEquals($published, $this->membersOfPayload($fieldDefinition));
    }

    /**
     * A group whose keys are tagged with nothing and declare nothing is laid out identically by both
     * paths too: an empty sub group list and null on every key member, never [] and false.
     *
     * @throws Exception
     */
    public function testBothPathsAgreeOnAGroupThatDeclaresNothing(): void
    {
        [$groupLayout, $fieldDefinition] = $this->layoutFromBothPaths([
            11 => $this->createRelation(11, self::INPUT_TYPE),
            12 => $this->createRelation(12, self::INPUT_TYPE),
        ]);

        $this->assertSame([], $groupLayout->getSubGroups());
        $this->assertSame([], $this->enrichedGroup($fieldDefinition)['subGroups']);
        $this->assertEquals($this->membersOfLayout($groupLayout), $this->membersOfPayload($fieldDefinition));
    }

    /**
     * @throws Exception
     */
    /**
     * The two members core adds on the object path, {@see Classificationstore::enrichLayoutDefinition()}:
     * a fallback tooltip of the key's name, with the assignment's description appended where it has
     * one, and the mandatory flag of the assignment merged into the key's own. The layout endpoint
     * used to add neither, so replacing an open layout with its answer dropped every help marker and
     * could let a mandatory key be hidden as empty.
     */
    public function testTheLayoutDefinitionCarriesTheFallbackTooltipAndTheAssignmentsMandatoryFlag(): void
    {
        $relations = [11 => $this->createRelation(11, self::INPUT_TYPE)];
        // a stored key definition carries its own name, which is what core reads for the fallback
        $relations[11]->setDefinition(
            (string) json_encode(self::INPUT_DEFINITION + ['name' => 'key11'])
        );
        $service = $this->createKeyGroupLayoutService(
            $this->createKeyConfigs($relations),
            $this->createKeyRelationResolver($relations)
        );

        $definition = $service->getLayoutDefinition($relations[11], self::FIELD_NAME);
        $this->assertSame('key11', $definition->getTooltip(), 'the key name stands in as the tooltip');
        $this->assertFalse($definition->getMandatory(), 'an assignment that is not mandatory leaves it alone');

        $relations[11]->setDescription('Outer diameter');
        $relations[11]->setMandatory(true);

        $definition = $service->getLayoutDefinition($relations[11], self::FIELD_NAME);
        $this->assertSame(
            'key11 - Outer diameter',
            $definition->getTooltip(),
            "the assignment's description is appended to the name"
        );
        $this->assertTrue($definition->getMandatory(), 'a mandatory assignment makes the key mandatory');
    }

    /**
     * A group with no label row keeps rendering its name, on both paths.
     *
     * @throws Exception
     */
    public function testBothPathsPublishTheSameGroupTitle(): void
    {
        [$groupLayout, $fieldDefinition] = $this->layoutFromBothPaths($this->createTaggedRelations());

        $this->assertSame(self::GROUP_NAME, $groupLayout->getTitle());
        $this->assertSame($groupLayout->getTitle(), $this->enrichedGroup($fieldDefinition)['title']);
    }

    /**
     * The group heading is resolved rather than copied from the name, and both paths resolve it:
     * the enricher used to write the name here whatever was stored.
     *
     * @throws Exception
     */
    public function testBothPathsResolveTheGroupHeadingFromItsLabelRow(): void
    {
        [$groupLayout, $fieldDefinition] = $this->layoutFromBothPaths(
            $this->createTaggedRelations(),
            [LabelEntityType::Group->value => [self::GROUP_ID => [self::LANGUAGE => self::GROUP_TITLE_DE]]]
        );

        $this->assertSame(self::GROUP_TITLE_DE, $groupLayout->getTitle());
        $this->assertSame($groupLayout->getTitle(), $this->enrichedGroup($fieldDefinition)['title']);
        $this->assertSame(self::GROUP_NAME, $groupLayout->getName(), 'the technical name is unchanged');
    }

    /**
     * The sub group vocabulary renders a heading the same way, and an entry with no label row keeps
     * its name.
     *
     * @throws Exception
     */
    public function testASubGroupHeadingIsResolvedAndFallsBackToItsName(): void
    {
        [$groupLayout] = $this->layoutFromBothPaths($this->createTaggedRelations());
        $this->assertSame(self::SUB_GROUP_NAME, $groupLayout->getSubGroups()[0]->getTitle());

        [$groupLayout] = $this->layoutFromBothPaths(
            $this->createTaggedRelations(),
            [LabelEntityType::SubGroup->value => [self::SUB_GROUP_ID => [self::LANGUAGE => self::SUB_GROUP_TITLE_DE]]]
        );
        $this->assertSame(self::SUB_GROUP_TITLE_DE, $groupLayout->getSubGroups()[0]->getTitle());
        $this->assertSame(self::SUB_GROUP_NAME, $groupLayout->getSubGroups()[0]->getName());
    }

    /**
     * What the frontend decides on is whether the heading is already written in the requested
     * language, not whether anything answered: a heading that fell back to the technical name is
     * the same string in every language and still wants translating.
     *
     * @throws Exception
     */
    public function testOnlyALabelRowMarksAHeadingAsAlreadyTranslated(): void
    {
        [$groupLayout] = $this->layoutFromBothPaths($this->createTaggedRelations());

        $this->assertFalse($groupLayout->isTitleTranslated(), 'the group fell back to its name');
        $this->assertFalse($groupLayout->getSubGroups()[0]->isTitleTranslated());

        [$groupLayout] = $this->layoutFromBothPaths($this->createTaggedRelations(), [
            LabelEntityType::Group->value => [self::GROUP_ID => [self::LANGUAGE => self::GROUP_TITLE_DE]],
            LabelEntityType::SubGroup->value => [
                self::SUB_GROUP_ID => [self::LANGUAGE => self::SUB_GROUP_TITLE_DE],
            ],
        ]);

        $this->assertTrue($groupLayout->isTitleTranslated());
        $this->assertTrue($groupLayout->getSubGroups()[0]->isTitleTranslated());
    }

    /**
     * Found live on 2026-12-02: the object path resolved a key's label and then published it with no
     * provenance at all, so the editor translated the text it had just been handed and i18next
     * auto-created a shared translation key named after the translated label. A key with no label
     * row still reports false, because its name is the same string in every language.
     *
     * @throws Exception
     */
    public function testOnlyALabelRowMarksAKeyAsAlreadyTranslated(): void
    {
        $keys = $this->enrichedKeys($this->createTaggedRelations());

        $this->assertFalse($keys[0]['titleTranslated'], 'the key fell back to its name');
        $this->assertFalse($keys[0]['tooltipTranslated']);

        $keys = $this->enrichedKeys($this->createTaggedRelations(), [
            LabelEntityType::Key->value => [self::TAGGED_KEY_ID => [self::LANGUAGE => self::KEY_TITLE_DE]],
        ]);

        $this->assertSame(self::KEY_TITLE_DE, $keys[0]['title']);
        $this->assertTrue($keys[0]['titleTranslated']);
        $this->assertTrue($keys[0]['tooltipTranslated'], 'the tooltip is composed from the label row too');
    }

    /**
     * The keys of the enriched payload, in relation order.
     *
     * @param KeyGroupRelation[] $relations keyed by key id, in relation order
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    private function enrichedKeys(array $relations, array $labelsByEntityType = []): array
    {
        [, $fieldDefinition] = $this->layoutFromBothPaths($relations, $labelsByEntityType);

        return array_values($this->enrichedGroup($fieldDefinition)['keys']);
    }

    /**
     * The one group, laid out by the endpoint and by the enricher, off the same relations, the same
     * key configurations and the same vocabulary.
     *
     * @param KeyGroupRelation[] $relations keyed by key id, in relation order
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType entity type value
     *        => entity id => language => stored label
     *
     * @return array{0: GroupLayout, 1: Classificationstore}
     *
     * @throws Exception
     */
    private function layoutFromBothPaths(array $relations, array $labelsByEntityType = []): array
    {
        $keyConfigs = $this->createKeyConfigs($relations);
        $keyRelationResolver = $this->createKeyRelationResolver($relations);
        $subGroupLayoutResolver = $this->createSubGroupLayoutResolver(
            $this->createSubGroupRepository(),
            $labelsByEntityType
        );
        $keyGroupLayoutService = $this->createKeyGroupLayoutService(
            $keyConfigs,
            $keyRelationResolver,
            $labelsByEntityType
        );

        $groupLayout = $this
            ->createGroupService(
                $keyRelationResolver,
                $keyGroupLayoutService,
                $subGroupLayoutResolver,
                $labelsByEntityType,
                $keyConfigs
            )
            ->getLayoutDefinition(self::GROUP_ID, new LayoutParameter(self::FIELD_NAME));

        $fieldDefinition = $this->createFieldDefinition($relations);
        $enricher = new ActiveGroupTitleEnricher(
            $this->createLabelResolver([], $labelsByEntityType),
            $this->createDefinitionCacheResolver($keyConfigs),
            $this->createLabelLanguageResolver(self::LANGUAGE, self::DEFAULT_LANGUAGE),
            $keyRelationResolver,
            $keyGroupLayoutService,
            $subGroupLayoutResolver,
            $this->createGroupConfigResolver()
        );
        $enricher->enrich($fieldDefinition);

        return [$groupLayout, $fieldDefinition];
    }

    /**
     * Key 11 declares qualified values and sits in a sub group, key 12 sits in one the vocabulary of
     * the store does not carry, key 13 sits in none and declares nothing.
     *
     * @return KeyGroupRelation[]
     */
    private function createTaggedRelations(): array
    {
        return [
            11 => $this->createRelation(11, MultiValueServiceResolver::MULTI_VALUE_TYPE, self::SUB_GROUP_A),
            12 => $this->createRelation(12, self::INPUT_TYPE, self::SUB_GROUP_B),
            13 => $this->createRelation(13, self::INPUT_TYPE),
        ];
    }

    private function createRelation(int $keyId, string $type, ?string $subGroup = null): KeyGroupRelation
    {
        $definition = $type === MultiValueServiceResolver::MULTI_VALUE_TYPE
            ? self::MULTI_VALUE_DEFINITION
            : self::INPUT_DEFINITION;

        $relation = new KeyGroupRelation();
        $relation->setKeyId($keyId);
        $relation->setGroupId(self::GROUP_ID);
        $relation->setName(sprintf('key%d', $keyId));
        $relation->setDescription('');
        $relation->setDefinition((string) json_encode($definition));
        $relation->setType($type);
        $relation->setSubGroup($subGroup);

        return $relation;
    }

    /**
     * @param KeyGroupRelation[] $relations
     *
     * @return array<int, KeyConfig>
     */
    private function createKeyConfigs(array $relations): array
    {
        $keyConfigs = [];

        foreach ($relations as $keyId => $relation) {
            $keyConfig = $this->createKeyConfig($keyId, $relation->getName());
            $keyConfig->setType($relation->getType());
            $keyConfig->setDefinition($relation->getDefinition());
            $keyConfigs[$keyId] = $keyConfig;
        }

        return $keyConfigs;
    }

    /**
     * @param KeyGroupRelation[] $relations
     *
     * @throws Exception
     */
    private function createKeyRelationResolver(array $relations): KeyRelationResolverInterface
    {
        $keyRelationResolver = $this->createMock(KeyRelationResolverInterface::class);
        $keyRelationResolver
            ->method('getByGroup')
            ->with(self::GROUP_ID)
            ->willReturn($relations);
        $keyRelationResolver
            ->method('getByGroups')
            ->willReturn([self::GROUP_ID => $relations]);

        return $keyRelationResolver;
    }

    /**
     * @param array<int, KeyConfig> $keyConfigs
     *
     * @throws Exception
     */
    private function createKeyGroupLayoutService(
        array $keyConfigs,
        KeyRelationResolverInterface $keyRelationResolver,
        array $labelsByEntityType = []
    ): KeyGroupLayoutService {
        $keyConfigResolver = $this->createMock(KeyConfigResolverInterface::class);
        $keyConfigResolver
            ->method('getById')
            ->willReturnCallback(static fn (int $keyId): ?KeyConfig => $keyConfigs[$keyId] ?? null);

        $serviceResolver = new MultiValueServiceResolver();

        return new KeyGroupLayoutService(
            $serviceResolver,
            $keyRelationResolver,
            $this->createMock(LayoutObjectResolverInterface::class),
            $keyConfigResolver,
            $this->definitionCacheAgreeingWith($keyConfigResolver),
            $this->createLabelResolver([], $labelsByEntityType),
            $this->createLabelLanguageResolver(self::LANGUAGE, self::DEFAULT_LANGUAGE),
            new InMemoryKeyLocalizationResolver(),
            new KeyQualifierResolver($serviceResolver),
            new ProvidedOptionNarrower(),
            $this->createOptionLabelLocalizer(),
            new NullLogger(),
            $this->createGroupTitleResolver()
        );
    }

    /**
     * @throws Exception
     */
    /**
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     * @param array<int, KeyConfig> $keyConfigs
     *
     * @throws Exception
     */
    private function createGroupService(
        KeyRelationResolverInterface $keyRelationResolver,
        KeyGroupLayoutService $keyGroupLayoutService,
        SubGroupLayoutResolver $subGroupLayoutResolver,
        array $labelsByEntityType = [],
        array $keyConfigs = []
    ): GroupService {
        $groupConfigRepository = $this->createMock(GroupConfigRepositoryInterface::class);
        $groupConfigRepository
            ->method('getById')
            ->with(self::GROUP_ID)
            ->willReturn($this->createGroupConfig());

        return new GroupService(
            $this->createMock(LayoutObjectResolverInterface::class),
            $groupConfigRepository,
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(GroupHydratorInterface::class),
            $keyRelationResolver,
            $keyGroupLayoutService,
            new GroupLayoutHydrator(
                $this->createLabelResolver([], $labelsByEntityType),
                $this->createLabelLanguageResolver(self::LANGUAGE, self::DEFAULT_LANGUAGE)
            ),
            $this->createMock(ClassDefinitionResolverInterface::class),
            $subGroupLayoutResolver,
            $this->createLabelLanguageResolver(self::LANGUAGE, self::DEFAULT_LANGUAGE),
            $this->createKeyTitleResolver($keyConfigs, [], $labelsByEntityType),
            $this->createGroupTitleResolver([self::GROUP_ID => $this->createGroupConfig()], $labelsByEntityType)
        );
    }

    private function createGroupConfig(): GroupConfig
    {
        $group = new GroupConfig();
        $group->setId(self::GROUP_ID);
        $group->setName(self::GROUP_NAME);
        $group->setDescription('Technical attributes');
        $group->setStoreId(self::STORE_ID);

        return $group;
    }

    /**
     * @throws Exception
     */
    private function createGroupConfigResolver(): GroupConfigResolverInterface
    {
        $groupConfigResolver = $this->createMock(GroupConfigResolverInterface::class);
        $groupConfigResolver
            ->method('getById')
            ->willReturnCallback(
                fn (int $groupId): ?GroupConfig => $groupId === self::GROUP_ID ? $this->createGroupConfig() : null
            );

        return $groupConfigResolver;
    }

    /**
     * The payload core builds for an already assigned group: the group, its keys and their
     * definitions, and nothing of what the two paths are held against each other on here.
     *
     * @param KeyGroupRelation[] $relations
     */
    private function createFieldDefinition(array $relations): Classificationstore
    {
        $keys = [];

        foreach ($relations as $keyId => $relation) {
            $definition = new Input();
            $definition->setName($relation->getName());
            // core fills an empty tooltip before the enricher sees the payload; mirror that here
            $definition->setTooltip($relation->getName());

            $keys[] = [
                'name' => $relation->getName(),
                'id' => $keyId,
                'description' => $relation->getDescription(),
                'localized' => null,
                'definition' => $definition,
            ];
        }

        $fieldDefinition = new Classificationstore();
        $fieldDefinition->setName(self::FIELD_NAME);
        $fieldDefinition->setStoreId(self::STORE_ID);
        $fieldDefinition->activeGroupDefinitions = [
            self::GROUP_ID => [
                'name' => self::GROUP_NAME,
                'id' => self::GROUP_ID,
                'description' => 'Technical attributes',
                'keys' => $keys,
            ],
        ];

        return $fieldDefinition;
    }

    /**
     * The enricher reads the key configuration off the definition cache the layout has already
     * filled; the layout service beside it resolves the same one through KeyConfigResolver.
     *
     * @param array<int, KeyConfig> $keyConfigs
     *
     * @throws Exception
     */
    private function createDefinitionCacheResolver(array $keyConfigs): DefinitionCacheResolverInterface
    {
        $definitionCacheResolver = $this->createMock(DefinitionCacheResolverInterface::class);
        $definitionCacheResolver
            ->method('get')
            ->willReturnCallback(static fn (int $keyId): ?KeyConfig => $keyConfigs[$keyId] ?? null);

        return $definitionCacheResolver;
    }

    /**
     * Only SUB_GROUP_A has a row: a dangling identifier is left out by both paths alike.
     *
     * @throws Exception
     */
    private function createSubGroupRepository(): SubGroupRepositoryInterface
    {
        $config = new SubGroupConfig();
        $config->setId(self::SUB_GROUP_ID);
        $config->setIdentifier(self::SUB_GROUP_A);
        $config->setName(self::SUB_GROUP_NAME);
        $config->setDescription('Dimensions of the product');

        $subGroupRepository = $this->createMock(SubGroupRepositoryInterface::class);
        $subGroupRepository
            ->method('getByIdentifiers')
            ->with(self::STORE_ID, $this->anything())
            ->willReturnCallback(
                static fn (int $storeId, array $identifiers): array => array_intersect_key(
                    [self::SUB_GROUP_A => $config],
                    array_flip($identifiers)
                )
            );

        return $subGroupRepository;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function membersOfLayout(GroupLayout $groupLayout): array
    {
        return array_map(
            static fn (KeyLayout $key): array => [
                'subGroup' => $key->getSubGroup(),
                'variants' => $key->getVariants(),
                'defaultVariant' => $key->getDefaultVariant(),
                'defaultVariantLabel' => $key->getDefaultVariantLabel(),
                'titleTranslated' => $key->isTitleTranslated(),
                'descriptionTranslated' => $key->isDescriptionTranslated(),
                'tooltipTranslated' => $key->isTooltipTranslated(),
            ],
            $groupLayout->getKeys()
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function membersOfPayload(Classificationstore $fieldDefinition): array
    {
        return array_map(
            static fn (array $key): array => array_intersect_key($key, array_flip(self::KEY_MEMBERS)),
            $this->enrichedGroup($fieldDefinition)['keys']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function enrichedGroup(Classificationstore $fieldDefinition): array
    {
        return $fieldDefinition->activeGroupDefinitions[self::GROUP_ID];
    }
}

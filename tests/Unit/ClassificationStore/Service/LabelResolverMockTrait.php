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

use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\GroupConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\GroupLayoutHydrator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\KeyTitleResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\KeyTitleResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizer;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\SubGroupLayoutResolver;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use Pimcore\Model\UserInterface;
use function array_values;

/**
 * A recording stand-in for core's label resolver. The language chain itself is core's to prove
 * (LabelResolverTest); what is mirrored here is only the rung the accessors end on - the key's own
 * title column, and then the technical name for getTitle() against null for getStoredTitle() - and
 * the provenance ResolvedLabel carries, which is what a stored label row answers and the title
 * column does not.
 *
 * @internal
 */
trait LabelResolverMockTrait
{
    private const string MOCK_LANGUAGE = 'de';

    private const string MOCK_DEFAULT_LANGUAGE = 'en';

    /**
     * @var list<array{method: string, ids: list<int>, language: string}>
     */
    private array $labelResolverCalls = [];

    /**
     * @param array<int, array<string, string>> $labels key id => language => stored label
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType entity type value
     *        => entity id => language => stored label, for the levels that are not keys
     * @param array<int, array<string, string>> $descriptions key id => language => stored description
     */
    private function createLabelResolver(
        array $labels = [],
        array $labelsByEntityType = [],
        array $descriptions = []
    ): ResolvedLabelProviderInterface {
        $labelsByEntityType[LabelEntityType::Key->value] ??= $labels;
        $resolver = $this->createMock(ResolvedLabelProviderInterface::class);

        $resolver
            ->method('preload')
            ->willReturnCallback(
                function (LabelEntityType $entityType, array $entityIds, string $language): void {
                    $this->labelResolverCalls[] = [
                        'method' => 'preload',
                        'ids' => array_values($entityIds),
                        'language' => $language,
                    ];
                }
            );

        $resolver
            ->method('getStoredTitle')
            ->willReturnCallback(
                fn (
                    StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
                    string $language
                ): ?string => $this
                    ->resolveStoredTitle('getStoredTitle', $labelsByEntityType, $entity, $language)
                    ->getValue()
            );

        $resolver
            ->method('getTitle')
            ->willReturnCallback(
                fn (
                    StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
                    string $language
                ): ?string => $this
                    ->resolveStoredTitle('getTitle', $labelsByEntityType, $entity, $language)
                    ->getValue() ?? $entity->getName()
            );

        $resolver
            ->method('resolveTitle')
            ->willReturnCallback(
                fn (
                    StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
                    string $language
                ): ResolvedLabel => $this->resolveStoredTitle(
                    'resolveTitle',
                    $labelsByEntityType,
                    $entity,
                    $language
                )
            );

        $resolver
            ->method('resolveDescription')
            ->willReturnCallback(
                fn (
                    StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
                    string $language
                ): ResolvedLabel => $this->resolveStoredDescription(
                    'resolveDescription',
                    $descriptions,
                    $entity,
                    $language
                )
            );

        return $resolver;
    }

    /**
     * @param array<int, array<string, string>> $labels key id => language => stored label
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     */
    private function createGroupLayoutHydrator(
        array $labels = [],
        array $labelsByEntityType = []
    ): GroupLayoutHydrator {
        return new GroupLayoutHydrator(
            $this->createLabelResolver($labels, $labelsByEntityType),
            $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE)
        );
    }

    /**
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     */
    private function createSubGroupLayoutResolver(
        SubGroupRepositoryInterface $subGroupRepository,
        array $labelsByEntityType = []
    ): SubGroupLayoutResolver {
        return new SubGroupLayoutResolver(
            $subGroupRepository,
            $this->createLabelResolver([], $labelsByEntityType),
            $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE)
        );
    }

    /**
     * The option-label localizer the layout service takes, backed by a stand-in holding the labels
     * named - none by default, which is the installation that has localized no option.
     *
     * @param array<int, array<string, array<string, string>>> $optionLabels key id => language =>
     *        option value => stored label
     */
    private function createOptionLabelLocalizer(array $optionLabels = []): OptionLabelLocalizer
    {
        return new OptionLabelLocalizer(
            new InMemoryOptionLabelResolver($optionLabels),
            $this->createLabelLanguageResolver(self::MOCK_LANGUAGE, self::MOCK_DEFAULT_LANGUAGE)
        );
    }

    /**
     * @param array<int, KeyConfig> $keyConfigs key id => configuration; any other id resolves to null
     * @param array<int, array<string, string>> $labels key id => language => stored label
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     */
    private function createKeyTitleResolver(
        array $keyConfigs = [],
        array $labels = [],
        array $labelsByEntityType = []
    ): KeyTitleResolverInterface {
        $keyConfigResolver = $this->createMock(KeyConfigResolverInterface::class);
        $keyConfigResolver
            ->method('getById')
            ->willReturnCallback(static fn (int $keyId): ?KeyConfig => $keyConfigs[$keyId] ?? null);

        return new KeyTitleResolver(
            $keyConfigResolver,
            $this->createLabelResolver($labels, $labelsByEntityType)
        );
    }

    /**
     * @param array<int, GroupConfig> $groupConfigs group id => configuration; any other id resolves to null
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     */
    private function createGroupTitleResolver(
        array $groupConfigs = [],
        array $labelsByEntityType = []
    ): GroupTitleResolverInterface {
        $groupConfigResolver = $this->createMock(GroupConfigResolverInterface::class);
        $groupConfigResolver
            ->method('getById')
            ->willReturnCallback(static fn (int $groupId): ?GroupConfig => $groupConfigs[$groupId] ?? null);

        return new GroupTitleResolver(
            $groupConfigResolver,
            $this->createLabelResolver([], $labelsByEntityType)
        );
    }

    private function createKeyConfig(int $keyId, string $name, ?string $title = null): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId($keyId);
        $keyConfig->setName($name);

        if ($title !== null) {
            $keyConfig->setTitle($title);
        }

        return $keyConfig;
    }

    /**
     * @param string|null $userLanguage the language of the current user, null to have no current
     *                                  user resolvable at all
     */
    private function createLabelLanguageResolver(
        ?string $userLanguage,
        ?string $defaultLanguage
    ): LabelLanguageResolverInterface {
        $securityService = $this->createMock(SecurityServiceInterface::class);

        if ($userLanguage === null) {
            $securityService
                ->method('getCurrentUser')
                ->willThrowException(new UserNotFoundException());
        } else {
            $user = $this->createMock(UserInterface::class);
            $user
                ->method('getLanguage')
                ->willReturn($userLanguage);

            $securityService
                ->method('getCurrentUser')
                ->willReturn($user);
        }

        $toolResolver = $this->createMock(ToolResolverInterface::class);
        $toolResolver
            ->method('getDefaultLanguage')
            ->willReturn($defaultLanguage);

        return new LabelLanguageResolver($securityService, $toolResolver);
    }

    /**
     * @return list<list<int>> the id list of every preload() call, in call order
     */
    private function preloadedIds(): array
    {
        $ids = [];

        foreach ($this->labelResolverCalls as $call) {
            if ($call['method'] === 'preload') {
                $ids[] = $call['ids'];
            }
        }

        return $ids;
    }

    /**
     * @return list<string> the method name of every recorded call, in call order
     */
    private function calledMethods(): array
    {
        $methods = [];

        foreach ($this->labelResolverCalls as $call) {
            $methods[] = $call['method'];
        }

        return $methods;
    }

    /**
     * @param array<string, array<int, array<string, string>>> $labelsByEntityType
     */
    private function resolveStoredTitle(
        string $method,
        array $labelsByEntityType,
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ResolvedLabel {
        $entityId = $entity->getId() ?? 0;

        $this->labelResolverCalls[] = ['method' => $method, 'ids' => [$entityId], 'language' => $language];

        $stored = $labelsByEntityType[self::entityTypeOf($entity)->value][$entityId][$language] ?? null;
        if ($stored !== null) {
            return ResolvedLabel::fromLabelRow($stored);
        }

        // only a key carries a title column, exactly as the real resolver has it
        $ownTitle = $entity instanceof KeyConfig ? $entity->getTitle() : null;

        return $ownTitle === null || $ownTitle === ''
            ? ResolvedLabel::none()
            : ResolvedLabel::fromOwnColumn($ownTitle);
    }

    /**
     * The description chain, which has no technical name below it: a stored label row, then the
     * entity's own description column, and then nothing - exactly as the real resolver has it.
     *
     * @param array<int, array<string, string>> $descriptions key id => language => stored description
     */
    private function resolveStoredDescription(
        string $method,
        array $descriptions,
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity,
        string $language
    ): ResolvedLabel {
        $entityId = $entity->getId() ?? 0;

        $this->labelResolverCalls[] = ['method' => $method, 'ids' => [$entityId], 'language' => $language];

        $stored = $descriptions[$entityId][$language] ?? null;
        if ($stored !== null) {
            return ResolvedLabel::fromLabelRow($stored);
        }

        $own = $entity->getDescription();

        return $own === null || $own === '' ? ResolvedLabel::none() : ResolvedLabel::fromOwnColumn($own);
    }

    private static function entityTypeOf(
        StoreConfig|CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity
    ): LabelEntityType {
        return match (true) {
            $entity instanceof StoreConfig => LabelEntityType::Store,
            $entity instanceof CollectionConfig => LabelEntityType::Collection,
            $entity instanceof GroupConfig => LabelEntityType::Group,
            $entity instanceof SubGroupConfig => LabelEntityType::SubGroup,
            $entity instanceof KeyConfig => LabelEntityType::Key,
        };
    }

    /**
     * A definition cache that agrees with the given key config resolver, because the real one
     * does: its miss path loads the configuration itself and returns it, never null for a key
     * that exists. A bare double would answer null and make the layout compose empty labels.
     */
    private function definitionCacheAgreeingWith(
        KeyConfigResolverInterface $keyConfigResolver
    ): DefinitionCacheResolverInterface {
        $definitionCacheResolver = $this->createMock(DefinitionCacheResolverInterface::class);
        $definitionCacheResolver
            ->method('get')
            ->willReturnCallback(
                static fn (int $keyId): ?KeyConfig => $keyConfigResolver->getById($keyId)
            );

        return $definitionCacheResolver;
    }
}

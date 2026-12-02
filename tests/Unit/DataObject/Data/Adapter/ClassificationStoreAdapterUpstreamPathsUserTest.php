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

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\ToolResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\GroupConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\QualifiedValueSerializerInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\StoreEngineResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ClassificationStoreAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\InheritanceData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreDefinition;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

/**
 * Upstream's rewrite resolves the languages of a key through createKeyLanguageResolver() and writes
 * through a FieldContextData of its own: a caller without a Studio session (e.g. the portal) still
 * has its explicit user carried through both, never the current user.
 *
 * @internal
 */
final class ClassificationStoreAdapterUpstreamPathsUserTest extends Unit
{
    private const int GROUP = 22;

    private const int KEY = 2;

    /**
     * @var UserInterface[]
     */
    private array $languageUsers = [];

    /**
     * @var FieldContextData[]
     */
    private array $contexts = [];

    /**
     * @throws Exception
     */
    public function testAC3InheritancePassesTheExplicitUserToTheKeyLanguageResolver(): void
    {
        $user = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);
        $container = $this->makeEmpty(Classificationstore::class);
        $adapter = $this->createAdapter(
            inheritanceService: $this->makeEmpty(InheritanceServiceInterface::class, [
                'getFieldInheritanceData' => function (
                    Concrete $object,
                    Data $definition,
                    string $key,
                    ?FieldContextData $contextData = null
                ): InheritanceData {
                    $this->contexts[] = $contextData;

                    return new InheritanceData(1);
                },
            ]),
        );

        $adapter->getFieldInheritance(
            $this->makeEmpty(Concrete::class, ['get' => $container]),
            $this->make(ClassificationstoreDefinition::class, [
                'isLocalized' => true,
                'recursiveGetActiveGroupsIds' => [self::GROUP => true],
                'getKeyConfiguration' => new KeyConfig(),
            ]),
            'myStore',
            new FieldContextData(resolveInheritedValue: true, user: $user)
        );

        $this->assertSame([$user], $this->languageUsers);
        $this->assertCount(2, $this->contexts);
        foreach ($this->contexts as $context) {
            $this->assertSame($user, $context->getUser());
            $this->assertTrue($context->shouldResolveInheritedValue());
        }
    }

    /**
     * @throws Exception
     */
    public function testAC3FullWritePassesTheExplicitUserToTheLanguageChecksAndTheKeysAdapter(): void
    {
        $user = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);

        $this->write($user, false);

        $this->assertNotEmpty($this->languageUsers);
        foreach ($this->languageUsers as $languageUser) {
            $this->assertSame($user, $languageUser);
        }
        $this->assertCount(2, $this->contexts);
        foreach ($this->contexts as $context) {
            $this->assertSame($user, $context->getUser());
        }
    }

    /**
     * @throws Exception
     */
    public function testAC3PatchPassesTheExplicitUserToTheLanguageChecksAndTheKeysAdapter(): void
    {
        $user = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);

        $this->write($user, true);

        $this->assertNotEmpty($this->languageUsers);
        foreach ($this->languageUsers as $languageUser) {
            $this->assertSame($user, $languageUser);
        }
        $this->assertCount(2, $this->contexts);
        foreach ($this->contexts as $context) {
            $this->assertSame($user, $context->getUser());
        }
    }

    /**
     * @throws Exception
     */
    private function write(UserInterface $user, bool $isPatch): void
    {
        $existingContainer = $this->make(Classificationstore::class, [
            'getObject' => $this->makeEmpty(Concrete::class),
            'setLocalizedKeyValue' => function () use (&$existingContainer) {
                return $existingContainer;
            },
        ]);

        $adapter = $this->createAdapter(
            dataAdapterService: $this->makeEmpty(DataAdapterServiceInterface::class, [
                'tryDataAdapter' => $this->makeEmpty(SetterDataInterface::class, [
                    'getDataForSetter' => function (
                        Concrete $element,
                        Data $fieldDefinition,
                        string $key,
                        array $data,
                        UserInterface $user,
                        ?FieldContextData $contextData = null,
                        bool $isPatch = false
                    ): string {
                        $this->contexts[] = $contextData;

                        return 'new-value';
                    },
                ]),
            ]),
        );

        $adapter->getDataForSetter(
            $this->makeEmpty(Concrete::class, ['get' => $existingContainer]),
            $this->make(ClassificationstoreDefinition::class, [
                'isLocalized' => true,
                'getKeyConfiguration' => new KeyConfig(),
            ]),
            'myStore',
            [
                'myStore' => [
                    self::GROUP => [
                        'default' => [self::KEY => 'language-independent-value'],
                        'de' => [self::KEY => 'german-value'],
                    ],
                    'activeGroups' => [self::GROUP => true],
                ],
            ],
            $user,
            isPatch: $isPatch
        );
    }

    private function createRelation(): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY);
        $relation->setGroupId(self::GROUP);
        $relation->setName('key-' . self::KEY);
        $relation->setType('input');
        $relation->setDefinition('{"fieldtype":"input"}');

        return $relation;
    }

    /**
     * @throws Exception
     */
    private function createAdapter(
        ?DataAdapterServiceInterface $dataAdapterService = null,
        ?InheritanceServiceInterface $inheritanceService = null,
    ): ClassificationStoreAdapter {
        $fieldDefinition = $this->makeEmpty(Data::class, ['getName' => 'inputField']);

        return new ClassificationStoreAdapter(
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $this->makeEmpty(DefinitionCacheResolverInterface::class, ['get' => new KeyConfig()]),
            $dataAdapterService ?? $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(GroupConfigResolverInterface::class),
            $inheritanceService ?? $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(KeyLocalizationResolverInterface::class, ['getLocalized' => null]),
            $this->makeEmpty(KeyQualifierResolverInterface::class, ['declaresQualifiers' => false]),
            $this->makeEmpty(KeyRelationResolverInterface::class, [
                'getByGroup' => [$this->createRelation()],
            ]),
            $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguagesWithLanguageIndependentValue' =>
                    function (Concrete $object, UserInterface $user): array {
                        $this->languageUsers[] = $user;

                        return ['default', 'de'];
                    },
            ]),
            $this->makeEmpty(QualifiedValueSerializerInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getFieldDefinitionFromJson' => $fieldDefinition,
                'getFieldDefinitionFromKeyConfig' => $fieldDefinition,
            ]),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()]),
            $this->makeEmpty(StoreEngineResolverInterface::class),
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']]),
        );
    }
}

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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreDefinition;
use Pimcore\Model\DataObject\Classificationstore;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\UserInterface;

/**
 * A caller without a Studio session (e.g. the portal) passes the Pimcore user explicitly.
 *
 * @internal
 */
final class ClassificationStoreAdapterExplicitUserTest extends Unit
{
    private ?UserInterface $languageUser = null;

    /**
     * @throws Exception
     */
    public function testAC1DetailDataUsesTheUserOfTheContextForTheLanguagePermissions(): void
    {
        $user = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()])
        );

        $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeStore(),
            $this->makeEmpty(ClassificationstoreDefinition::class, ['isLocalized' => true]),
            new FieldContextData(user: $user)
        );

        $this->assertSame($user, $this->languageUser);
    }

    /**
     * @throws Exception
     */
    public function testAC1NormalizeUsesTheExplicitUserForTheLanguagePermissions(): void
    {
        $user = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()])
        );

        $adapter->normalize(
            $this->makeStore(),
            $this->makeEmpty(ClassificationstoreDefinition::class, ['isLocalized' => true]),
            $user
        );

        $this->assertSame($user, $this->languageUser);
    }

    /**
     * @throws Exception
     */
    public function testAC2DetailDataWithoutAUserFallsBackToTheCurrentUser(): void
    {
        $currentUser = $this->makeEmpty(UserInterface::class, ['isAdmin' => false]);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::once($currentUser)])
        );

        $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeStore(),
            $this->makeEmpty(ClassificationstoreDefinition::class, ['isLocalized' => true]),
            new FieldContextData()
        );

        $this->assertSame($currentUser, $this->languageUser);
    }

    private function makeStore(): Classificationstore
    {
        return $this->makeEmpty(Classificationstore::class, [
            'getObject' => $this->makeEmpty(Concrete::class),
            'getActiveGroups' => [10 => true],
            'getGroupCollectionMappings' => [],
        ]);
    }

    private function makeRelation(): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(100);

        return $relation;
    }

    private function createAdapter(SecurityServiceInterface $securityService): ClassificationStoreAdapter
    {
        return new ClassificationStoreAdapter(
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
            $this->makeEmpty(DefinitionCacheResolverInterface::class),
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(GroupConfigResolverInterface::class, ['getById' => new GroupConfig()]),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(KeyLocalizationResolverInterface::class),
            $this->makeEmpty(KeyQualifierResolverInterface::class),
            $this->makeEmpty(KeyRelationResolverInterface::class, [
                'getByGroups' => [10 => [$this->makeRelation()]],
            ]),
            $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguagesWithLanguageIndependentValue' =>
                    function (Concrete $object, UserInterface $user): array {
                        $this->languageUser = $user;

                        return ['default', 'en'];
                    },
            ]),
            $this->makeEmpty(QualifiedValueSerializerInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $securityService,
            $this->makeEmpty(StoreEngineResolverInterface::class),
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']]),
        );
    }
}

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
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Localizedfield;
use Pimcore\Model\UserInterface;

/**
 * A caller without a Studio session (e.g. the portal) passes the Pimcore user explicitly.
 *
 * @internal
 */
final class LocalizedFieldsAdapterExplicitUserTest extends Unit
{
    private ?UserInterface $languageUser = null;

    /**
     * @throws Exception
     */
    public function testAC1DetailDataUsesTheUserOfTheContextForTheLanguagePermissions(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()])
        );

        $result = $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeLocalizedField(),
            $this->makeFieldDefinition(),
            new FieldContextData(user: $user)
        );

        $this->assertSame($user, $this->languageUser);
        $this->assertSame(['en'], array_keys($result['title']));
    }

    /**
     * @throws Exception
     */
    public function testAC1FieldInheritanceUsesTheUserOfTheContextForTheLanguagePermissions(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()])
        );

        $adapter->getFieldInheritance(
            $this->makeEmpty(Concrete::class),
            $this->makeFieldDefinition(),
            'localizedfields',
            new FieldContextData(resolveInheritedValue: true, user: $user)
        );

        $this->assertSame($user, $this->languageUser);
    }

    /**
     * @throws Exception
     */
    public function testAC1NormalizeUsesTheExplicitUserForTheLanguagePermissions(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()])
        );

        $adapter->normalize($this->makeLocalizedField(), $this->makeFieldDefinition(), $user);

        $this->assertSame($user, $this->languageUser);
    }

    /**
     * @throws Exception
     */
    public function testAC2DetailDataWithoutAUserFallsBackToTheCurrentUser(): void
    {
        $currentUser = $this->makeEmpty(UserInterface::class);
        $adapter = $this->createAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::once($currentUser)])
        );

        $adapter->getDetailData(
            $this->makeEmpty(Concrete::class),
            $this->makeLocalizedField(),
            $this->makeFieldDefinition(),
            new FieldContextData()
        );

        $this->assertSame($currentUser, $this->languageUser);
    }

    private function makeFieldDefinition(): Localizedfields
    {
        return $this->makeEmpty(Localizedfields::class, [
            'normalize' => ['en' => ['title' => 'Title'], 'de' => ['title' => 'Titel']],
            'getFieldDefinitions' => ['title' => $this->makeEmpty(Input::class, ['getName' => 'title'])],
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

    private function createAdapter(SecurityServiceInterface $securityService): LocalizedFieldsAdapter
    {
        return new LocalizedFieldsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(InheritanceServiceInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguages' => function (Concrete $object, UserInterface $user): array {
                    $this->languageUser = $user;

                    return ['en'];
                },
            ]),
            $securityService,
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']])
        );
    }
}

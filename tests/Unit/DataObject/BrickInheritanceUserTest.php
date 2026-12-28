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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\Objectbrick\DefinitionResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\LocalizedFieldsAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Adapter\ObjectBricksAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Data\Model\FieldContextData;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataAdapterServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\InheritanceServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\Objectbricks;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Objectbrick;
use Pimcore\Model\DataObject\Objectbrick\Data\AbstractData as BrickItem;
use Pimcore\Model\DataObject\Objectbrick\Definition as BrickDefinition;
use Pimcore\Model\UserInterface;

/**
 * The inheritance read of an object brick carries the user of the context into each brick's localized fields,
 * so a caller without a Studio session (e.g. the portal) gets the languages of its own user.
 *
 * @internal
 */
final class BrickInheritanceUserTest extends Unit
{
    /** @var UserInterface[] */
    private array $languageUsers = [];

    /**
     * @throws Exception
     */
    public function testAC1BrickInheritanceAsksForTheAllowedLanguagesWithTheUserOfTheContext(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
        $localizedAdapter = $this->createLocalizedAdapter();
        $contexts = [];
        $inheritanceService = $this->makeEmpty(InheritanceServiceInterface::class, [
            'processFieldDefinition' => function (
                Concrete $object,
                Data $fd,
                string $key,
                ?FieldContextData $context = null
            ) use ($localizedAdapter, &$contexts): array {
                $contexts[] = $context;

                return $localizedAdapter->getFieldInheritance($object, $fd, $key, $context);
            },
        ]);
        $bricks = [
            'first' => $this->makeEmpty(BrickItem::class),
            'second' => $this->makeEmpty(BrickItem::class),
        ];
        $adapter = new ObjectBricksAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(DefinitionResolverInterface::class, [
                'getByKey' => $this->makeEmpty(BrickDefinition::class, [
                    'getFieldDefinitions' => ['localizedfields' => $this->makeLocalizedDefinition()],
                ]),
            ]),
            $inheritanceService,
        );
        $object = $this->makeEmpty(Concrete::class, [
            'get' => $this->makeEmpty(Objectbrick::class, [
                'getAllowedBrickTypes' => ['first', 'second'],
                'get' => static fn (string $type) => $bricks[$type],
            ]),
        ]);

        $result = $adapter->getFieldInheritance(
            $object,
            new Objectbricks(),
            'bricks',
            new FieldContextData(language: 'en', resolveInheritedValue: true, user: $user)
        );

        $this->assertSame([$user, $user], $this->languageUsers);
        $this->assertCount(2, $contexts);
        foreach (['first', 'second'] as $position => $type) {
            $this->assertSame($bricks[$type], $contexts[$position]->getContextObject());
            $this->assertSame($user, $contexts[$position]->getUser());
            $this->assertSame('en', $contexts[$position]->getLanguage());
            $this->assertTrue($contexts[$position]->shouldResolveInheritedValue());
            $this->assertSame(['title' => ['en' => ['inherited']]], $result[$type]['localizedfields']);
        }
    }

    private function createLocalizedAdapter(): LocalizedFieldsAdapter
    {
        return new LocalizedFieldsAdapter(
            $this->makeEmpty(DataAdapterServiceInterface::class),
            $this->makeEmpty(DataServiceInterface::class),
            $this->makeEmpty(InheritanceServiceInterface::class, ['processFieldDefinition' => ['inherited']]),
            $this->makeEmpty(LanguageServiceInterface::class, [
                'getUserAllowedLanguages' => function (Concrete $object, UserInterface $user): array {
                    $this->languageUsers[] = $user;

                    return ['en'];
                },
            ]),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => Expected::never()]),
            $this->makeEmpty(ToolResolverInterface::class, ['getValidLanguages' => ['en', 'de']])
        );
    }

    private function makeLocalizedDefinition(): Localizedfields
    {
        return $this->makeEmpty(Localizedfields::class, [
            'getName' => 'localizedfields',
            'getFieldType' => 'localizedfields',
            'getFieldDefinitions' => ['title' => $this->makeEmpty(Input::class, ['getName' => 'title'])],
        ]);
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Element\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectFolderResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementFolderService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Model\Asset\Folder;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class ElementFolderServiceTest extends Unit
{
    private int $lookups = 0;

    private int $created = 0;

    protected function _before(): void
    {
        $this->lookups = 0;
        $this->created = 0;
    }

    /**
     * An existing child must not be told to a user who may not create below the parent: the answer is the same
     * whether the key is taken or not.
     *
     * @dataProvider childProvider
     *
     * @throws Exception
     */
    public function testCreateWithoutCreatePermissionIsForbiddenWhetherTheKeyExistsOrNot(bool $keyExists): void
    {
        $service = $this->createService(createAllowed: false, keyExists: $keyExists);

        try {
            $service->createFolderByType(5, ElementTypes::TYPE_ASSET, 'name', $this->makeEmpty(UserInterface::class));
            $this->fail('Creating without the create permission must be refused');
        } catch (ForbiddenException) {
            $this->assertSame(0, $this->lookups);
            $this->assertSame(0, $this->created);
        }
    }

    public static function childProvider(): array
    {
        return ['existing key' => [true], 'unused key' => [false]];
    }

    /**
     * @throws Exception
     */
    public function testExistingKeyIsReportedToAUserWhoMayCreate(): void
    {
        $service = $this->createService(createAllowed: true, keyExists: true);

        $this->expectException(ElementExistsException::class);

        try {
            $service->createFolderByType(5, ElementTypes::TYPE_ASSET, 'name', $this->makeEmpty(UserInterface::class));
        } finally {
            $this->assertSame(1, $this->lookups);
            $this->assertSame(0, $this->created);
        }
    }

    /**
     * @throws Exception
     */
    public function testFolderIsCreatedForAUserWhoMayCreate(): void
    {
        $service = $this->createService(createAllowed: true, keyExists: false);

        $service->createFolderByType(5, ElementTypes::TYPE_ASSET, 'name', $this->makeEmpty(UserInterface::class));

        $this->assertSame(1, $this->lookups);
        $this->assertSame(1, $this->created);
    }

    /**
     * @throws Exception
     */
    private function createService(bool $createAllowed, bool $keyExists): ElementFolderService
    {
        $parent = $this->makeEmpty(Folder::class, [
            'getRealFullPath' => '/parent',
            'isAllowed' => static fn (string $permission): bool => $permission !== 'create' || $createAllowed,
        ]);

        return new ElementFolderService(
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
            $this->makeEmpty(DataObjectFolderResolverInterface::class),
            $this->makeEmpty(DocumentResolverInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getValidKey' => static fn (string $name): string => $name,
                'getElementByPath' => function () use ($keyExists): ?ElementInterface {
                    ++$this->lookups;

                    return $keyExists ? $this->makeEmpty(Folder::class) : null;
                },
            ]),
            $this->makeEmpty(ElementServiceInterface::class, [
                'getAllowedElementById' => $parent,
            ]),
            $this->makeEmpty(AssetResolverInterface::class, [
                'create' => function () use ($parent): Folder {
                    ++$this->created;

                    return $parent;
                },
            ]),
        );
    }
}

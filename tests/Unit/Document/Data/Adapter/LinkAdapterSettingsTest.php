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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Data\Adapter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\LinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use function in_array;

final class LinkAdapterSettingsTest extends Unit
{
    /**
     * @param array<string, ElementInterface> $elementsByType
     * @param array<string> $deniedPermissions
     * @param array<int, array{int, string}> $calls
     */
    private function createAdapter(
        array $elementsByType = [],
        array $deniedPermissions = [],
        array &$calls = []
    ): LinkAdapter {
        $resolver = $this->createMock(ServiceResolverInterface::class);
        $resolver->method('getElementByPath')->willReturnCallback(
            static fn (string $type, string $path): ?ElementInterface => $elementsByType[$type] ?? null
        );

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('hasElementPermission')->willReturnCallback(
            static function (ElementInterface $element, UserInterface $user, string $permission) use (
                $deniedPermissions,
                &$calls
            ): void {
                $calls[] = [$element->getId(), $permission];
                if (in_array($permission, $deniedPermissions, true)) {
                    throw new ForbiddenException();
                }
            }
        );

        return new LinkAdapter($resolver, $security);
    }

    private function createTarget(int $id): ElementInterface
    {
        $target = $this->createMock(ElementInterface::class);
        $target->method('getId')->willReturn($id);

        return $target;
    }

    private function createLink(): Link
    {
        $link = new class() extends Link {
            private ?int $storedInternal = null;

            public function setInternal(?int $internal): static
            {
                $this->storedInternal = $internal === 0 ? null : $internal;

                return $this;
            }

            public function getInternal(): ?int
            {
                return $this->storedInternal;
            }
        };
        $link->setLinktype('internal');
        $link->setInternalType('document');
        $link->setInternal(5);

        return $link;
    }

    private function user(): UserInterface
    {
        return $this->createMock(UserInterface::class);
    }

    public function testViewPermissionOnLinkTargetIsRequired(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter(['document' => $this->createTarget(99)], [ElementPermissions::VIEW_PERMISSION]);

        $thrown = false;

        try {
            $adapter->setData($link, ['settingsData' => ['path' => '/secret', 'linkType' => 'internal']], $this->user());
        } catch (ForbiddenException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Unviewable link target must be refused');
        $this->assertSame(5, $link->getInternal());
    }

    public function testViewPermissionOnExplicitInternalTargetIsRequired(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter(['asset' => $this->createTarget(99)], [ElementPermissions::VIEW_PERMISSION]);

        $thrown = false;

        try {
            $adapter->setData($link, ['settingsData' => [
                'path' => '/secret',
                'linkType' => 'internal',
                'internalType' => 'asset',
            ]], $this->user());
        } catch (ForbiddenException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Unviewable explicit link target must be refused');
        $this->assertSame('document', $link->getInternalType());
        $this->assertSame(5, $link->getInternal());
    }

    public function testViewableTargetIsStoredAndChecked(): void
    {
        $link = $this->createLink();
        $calls = [];
        $adapter = $this->createAdapter(['asset' => $this->createTarget(77)], [], $calls);

        $adapter->setData($link, ['settingsData' => [
            'path' => '/a.jpg',
            'linkType' => 'internal',
            'internalType' => 'asset',
        ]], $this->user());

        $this->assertSame(77, $link->getInternal());
        $this->assertSame('asset', $link->getInternalType());
        $this->assertContains([77, ElementPermissions::VIEW_PERMISSION], $calls);
    }

    public function testUnchangedTargetDoesNotRequireView(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter(['document' => $this->createTarget(5)], [ElementPermissions::VIEW_PERMISSION]);

        $adapter->setData($link, ['settingsData' => ['path' => '/same', 'linkType' => 'internal']], $this->user());

        $this->assertSame(5, $link->getInternal());
        $this->assertSame('document', $link->getInternalType());
    }

    public function testRawInternalIsIgnoredForUnresolvablePath(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter();

        $adapter->setData($link, ['settingsData' => ['path' => '/nowhere', 'linkType' => 'internal', 'internal' => 1234]], $this->user());

        $this->assertSame('direct', $link->getLinktype());
        $this->assertSame('/nowhere', $link->getDirect());
        $this->assertNull($link->getInternal());
    }

    public function testRawInternalIsIgnoredWhenPathIsEmpty(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter();

        $adapter->setData($link, ['settingsData' => ['path' => '', 'internal' => 1234]], $this->user());

        $this->assertNull($link->getInternal());
    }

    public function testSettingsPermissionIsRequired(): void
    {
        $link = $this->createLink();
        $adapter = $this->createAdapter([], [ElementPermissions::SETTINGS_PERMISSION]);

        $thrown = false;

        try {
            $adapter->setData($link, ['settingsData' => ['path' => '/x', 'linkType' => 'internal']], $this->user());
        } catch (ForbiddenException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Missing settings permission must be refused');
        $this->assertSame('internal', $link->getLinktype());
        $this->assertSame(5, $link->getInternal());
    }
}

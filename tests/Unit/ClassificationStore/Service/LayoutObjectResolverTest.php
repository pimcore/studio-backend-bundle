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
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LayoutObjectResolver;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;

/**
 * @internal
 */
final class LayoutObjectResolverTest extends Unit
{
    private const int OBJECT_ID = 1167;

    public function testAnOmittedObjectIdIsServedWithoutAnObject(): void
    {
        $this->assertNull($this->createResolver(null)->resolve(null));
    }

    public function testAViewableObjectIsResolved(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->method('isAllowed')->willReturnCallback(static fn (string $type): bool => $type === 'view');

        $this->assertSame($object, $this->createResolver($object)->resolve(self::OBJECT_ID));
    }

    /**
     * An object the user may not even list is answered like one that does not exist.
     */
    public function testAHiddenObjectIsNotFoundLikeAMissingOne(): void
    {
        $hidden = $this->createMock(Concrete::class);
        $hidden->method('isAllowed')->willReturn(false);

        foreach ([$hidden, null] as $element) {
            try {
                $this->createResolver($element)->resolve(self::OBJECT_ID);
                $this->fail('Expected the object to be refused.');
            } catch (NotFoundException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }
    }

    public function testAnObjectThatIsOnlyListableIsForbidden(): void
    {
        $listable = $this->createMock(Concrete::class);
        $listable->method('isAllowed')->willReturnCallback(static fn (string $type): bool => $type === 'list');

        $this->expectException(ForbiddenException::class);
        $this->createResolver($listable)->resolve(self::OBJECT_ID);
    }

    /**
     * An ID that was supplied has to resolve: zero is one that does not, and is not read as an omission.
     */
    public function testAZeroObjectIdIsStillNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->createResolver(null)->resolve(0);
    }

    /**
     * A viewable element that is not a concrete object (a folder) has no layout.
     */
    public function testAViewableFolderIsNotFound(): void
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('isAllowed')->willReturn(true);

        $this->expectException(NotFoundException::class);
        $this->createResolver($folder)->resolve(self::OBJECT_ID);
    }

    private function createResolver(?object $element): LayoutObjectResolver
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver->method('getElementById')->willReturn($element);

        $concreteResolver = $this->createMock(ConcreteObjectResolverInterface::class);
        $concreteResolver->method('getById')
            ->willReturn($element instanceof Concrete ? $element : null);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn(new User());

        return new LayoutObjectResolver($concreteResolver, $serviceResolver, $securityService);
    }
}

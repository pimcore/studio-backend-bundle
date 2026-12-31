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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Class\Repository;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinition\CustomLayout\CustomLayoutResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Class\MappedParameter\CustomLayoutNewParameters;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository\CustomLayoutRepository;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\HttpResponseCodes;
use Pimcore\Model\DataObject\ClassDefinition\CustomLayout;
use Pimcore\Model\UserInterface;

/**
 * Creating a custom layout with an id that is taken must not replace the stored layout:
 * the core save treats an existing id as an update.
 *
 * @internal
 */
final class CustomLayoutRepositoryCreateTest extends Unit
{
    private const LAYOUT_ID = 'existingLayout';

    /**
     * @throws Exception
     */
    public function testExistingIdIsRejectedWithoutSaving(): void
    {
        $resolver = $this->createMock(CustomLayoutResolverInterface::class);
        $resolver->method('getById')->with(self::LAYOUT_ID)
            ->willReturn($this->createMock(CustomLayout::class));
        $resolver->expects($this->never())->method('create');

        $repository = $this->createRepository($resolver);

        try {
            $repository->createCustomLayout(self::LAYOUT_ID, new CustomLayoutNewParameters('name', 'CAR'));
            $this->fail('Expected an ElementExistsException');
        } catch (ElementExistsException $exception) {
            $this->assertSame(HttpResponseCodes::CONFLICT->value, $exception->getStatusCode());
        }
    }

    /**
     * @throws Exception
     */
    public function testFreeIdIsCreated(): void
    {
        $customLayout = $this->createMock(CustomLayout::class);
        $customLayout->expects($this->once())->method('save');

        $resolver = $this->createMock(CustomLayoutResolverInterface::class);
        $resolver->method('getById')->with(self::LAYOUT_ID)->willReturn(null);
        $resolver->expects($this->once())->method('create')
            ->with($this->callback(
                static fn (array $values): bool => $values['id'] === self::LAYOUT_ID
                    && $values['classId'] === 'CAR'
                    && $values['userOwner'] === 7
            ))
            ->willReturn($customLayout);

        $repository = $this->createRepository($resolver);

        $this->assertSame(
            $customLayout,
            $repository->createCustomLayout(self::LAYOUT_ID, new CustomLayoutNewParameters('name', 'CAR'))
        );
    }

    /**
     * @throws Exception
     */
    public function testResolverFailureCountsAsFreeId(): void
    {
        $customLayout = $this->createMock(CustomLayout::class);
        $customLayout->expects($this->once())->method('save');

        $resolver = $this->createMock(CustomLayoutResolverInterface::class);
        $resolver->method('getById')->willThrowException(new Exception('not found'));
        $resolver->method('create')->willReturn($customLayout);

        $repository = $this->createRepository($resolver);

        $this->assertSame(
            $customLayout,
            $repository->createCustomLayout(self::LAYOUT_ID, new CustomLayoutNewParameters('name', 'CAR'))
        );
    }

    /**
     * @throws Exception
     */
    private function createRepository(CustomLayoutResolverInterface $resolver): CustomLayoutRepository
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(7);

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        return new CustomLayoutRepository(
            $this->createMock(ClassDefinitionServiceResolverInterface::class),
            $resolver,
            $securityService
        );
    }
}

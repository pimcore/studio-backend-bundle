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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Security\Voter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\ElementTypePermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Model\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * @internal
 */
final class ElementTypePermissionVoterTest extends Unit
{
    /**
     * @dataProvider typeProvider
     */
    public function testAsksForThePermissionOfTheElementType(string $elementType, string $permission): void
    {
        $user = $this->createMock(UserInterface::class);
        $user->expects($this->once())->method('isAllowed')->with($permission)->willReturn(true);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($elementType, $user));
    }

    public function testDeniesAnUnknownElementType(): void
    {
        $user = $this->createMock(UserInterface::class);
        $user->expects($this->never())->method('isAllowed');

        $this->assertSame(VoterInterface::ACCESS_DENIED, $this->vote('unknown', $user));
    }

    public static function typeProvider(): array
    {
        return [
            'asset' => ['asset', 'assets'],
            'document' => ['document', 'documents'],
            'data object' => ['data-object', 'objects'],
            'object' => ['object', 'objects'],
        ];
    }

    private function vote(string $elementType, UserInterface $user): int
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request(attributes: ['elementType' => $elementType]));

        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->method('getCurrentUser')->willReturn($user);

        return (new ElementTypePermissionVoter($requestStack, $securityService))->vote(
            $this->createMock(TokenInterface::class),
            null,
            [UserPermissions::ELEMENT_TYPE_PERMISSION->value]
        );
    }
}

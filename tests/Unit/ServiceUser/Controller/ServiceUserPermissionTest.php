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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ServiceUser\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\CreateController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\CreateFromUserController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\DeactivateController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\DeleteController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\IssueMcpTokenController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\RevokeMcpTokensController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\RotateSecretController;
use Pimcore\Bundle\StudioBackendBundle\ServiceUser\Controller\UpdateController;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use ReflectionAttribute;
use ReflectionMethod;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use function array_map;

/**
 * @internal
 */
final class ServiceUserPermissionTest extends Unit
{
    public function testCredentialActionsRequireAnAdministrator(): void
    {
        $actions = [
            [IssueMcpTokenController::class, 'issueMcpToken'],
            [RotateSecretController::class, 'rotateSecret'],
            [CreateFromUserController::class, 'createServiceUserFromUser'],
        ];

        foreach ($actions as [$controller, $method]) {
            $this->assertSame(
                [UserPermissions::PIMCORE_ADMIN->value],
                $this->grants($controller, $method),
                $controller
            );
        }
    }

    public function testManagingServiceUsersStaysWithUserManagement(): void
    {
        $actions = [
            [CreateController::class, 'createServiceUser'],
            [UpdateController::class, 'updateServiceUser'],
            [DeactivateController::class, 'deactivateServiceUser'],
            [DeleteController::class, 'deleteServiceUser'],
            [RevokeMcpTokensController::class, 'revokeMcpTokens'],
        ];

        foreach ($actions as [$controller, $method]) {
            $this->assertSame(
                [UserPermissions::USER_MANAGEMENT->value],
                $this->grants($controller, $method),
                $controller
            );
        }
    }

    /**
     * @param class-string $controller
     *
     * @return list<mixed>
     */
    private function grants(string $controller, string $method): array
    {
        return array_map(
            static fn (ReflectionAttribute $attribute): mixed => $attribute->newInstance()->attribute,
            (new ReflectionMethod($controller, $method))->getAttributes(IsGranted::class)
        );
    }
}

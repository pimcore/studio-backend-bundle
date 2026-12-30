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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Lib\Tools\FrontendResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\PageService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;

/**
 * The pretty-URL uniqueness check answers only for a document the user may view and edit the settings of.
 *
 * @internal
 */
final class PageServicePrettyUrlPermissionTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testHiddenDocumentIsRefusedBeforeAnyUniquenessAnswer(): void
    {
        $requested = [];
        $service = $this->getService(
            $this->makeEmpty(Page::class, ['getId' => 5]),
            static function (ElementInterface $element, User $user, array $permissions) use (&$requested): void {
                $requested = $permissions;

                throw new ForbiddenException();
            }
        );

        try {
            $service->checkPrettyUrl('/some-url', 5);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame(
                [ElementPermissions::VIEW_PERMISSION, ElementPermissions::SETTINGS_PERMISSION],
                $requested
            );
        }
    }

    /**
     * @throws Exception
     */
    public function testMissingDocumentIsNotFound(): void
    {
        $service = $this->getService(null, static function (): void {
        });

        $this->expectException(NotFoundException::class);

        $service->checkPrettyUrl('/some-url', 99);
    }

    /**
     * A viewable document reaches the URL validation (422), a hidden one never does.
     *
     * @throws Exception
     */
    public function testViewableDocumentReachesTheValidation(): void
    {
        $service = $this->getService($this->makeEmpty(Page::class, ['getId' => 5]), static function (): void {
        });

        $this->expectException(ValidationFailedException::class);
        $this->expectExceptionMessage('URL must start with /.');

        $service->checkPrettyUrl('no-slash', 5);
    }

    /**
     * @throws Exception
     */
    private function getService(?Page $document, callable $permissionCheck): PageService
    {
        return new PageService(
            $this->makeEmpty(FrontendResolverInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementById' => $document]),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => new User(),
                'hasElementPermissions' => $permissionCheck,
            ]),
        );
    }
}

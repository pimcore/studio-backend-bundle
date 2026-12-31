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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Controller\DocType\GetTypesController;
use Pimcore\Bundle\StudioBackendBundle\Document\Controller\PageSnippet\GetAvailableControllersController;
use Pimcore\Bundle\StudioBackendBundle\Document\Controller\PageSnippet\GetAvailableTemplatesController;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocTypeServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\PageSnippetServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\HasOneOfUserPermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Security\Voter\UserPermissionVoter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Model\User;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The controller, template and doc-type type lists need the documents or the document_types permission.
 *
 * @internal
 */
final class TypeListsPermissionTest extends Unit
{
    private const string CONTROLLERS = 'controllers';

    private const string TEMPLATES = 'templates';

    private const string TYPES = 'types';

    /**
     * @return iterable<string, array{string, array<int, string>, bool, bool}>
     */
    public static function accessProvider(): iterable
    {
        foreach ([self::CONTROLLERS, self::TEMPLATES, self::TYPES] as $list) {
            yield $list . ': documents' => [$list, [UserPermissions::DOCUMENTS->value], false, true];
            yield $list . ': document_types' => [$list, [UserPermissions::DOCUMENT_TYPES->value], false, true];
            yield $list . ': admin' => [$list, [], true, true];
            yield $list . ': assets only' => [$list, [UserPermissions::ASSETS->value], false, false];
            yield $list . ': no permission' => [$list, [], false, false];
        }
    }

    /**
     * @dataProvider accessProvider
     *
     * @param array<int, string> $permissions
     */
    public function testAccess(string $list, array $permissions, bool $isAdmin, bool $granted): void
    {
        if (!$granted) {
            $this->expectException(ForbiddenException::class);
        }

        $response = $this->call($list, $permissions, $isAdmin);

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * @param array<int, string> $permissions
     */
    private function call(string $list, array $permissions, bool $isAdmin): JsonResponse
    {
        $user = (new User())->setAdmin($isAdmin)->setPermissions($permissions);
        $securityService = $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $user]);
        $cacheResolver = $this->makeEmpty(CacheResolverInterface::class, [
            'load' => [
                UserPermissions::DOCUMENTS->value,
                UserPermissions::DOCUMENT_TYPES->value,
                UserPermissions::ASSETS->value,
            ],
        ]);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new NullToken());
        $authorizationChecker = new AuthorizationChecker(
            $tokenStorage,
            new AccessDecisionManager([
                new UserPermissionVoter(
                    $cacheResolver,
                    $this->makeEmpty(DbResolverInterface::class),
                    $securityService
                ),
                new HasOneOfUserPermissionVoter($securityService),
            ])
        );
        $container = new Container();
        $container->set('security.authorization_checker', $authorizationChecker);

        $serializer = $this->makeEmpty(SerializerInterface::class, ['serialize' => '{"items":[]}']);
        $pageSnippetService = $this->makeEmpty(PageSnippetServiceInterface::class, [
            'getAvailableControllers' => [],
            'getAvailableTemplates' => [],
        ]);

        if ($list === self::CONTROLLERS) {
            $controller = new GetAvailableControllersController($serializer, $pageSnippetService);
            $controller->setContainer($container);

            return $controller->getAvailableControllers();
        }

        if ($list === self::TEMPLATES) {
            $controller = new GetAvailableTemplatesController($serializer, $pageSnippetService);
            $controller->setContainer($container);

            return $controller->getAvailableTemplates();
        }

        $controller = new GetTypesController(
            $serializer,
            $this->makeEmpty(DocTypeServiceInterface::class, ['listDocTypeTypes' => []])
        );
        $controller->setContainer($container);

        return $controller->getTypes();
    }
}

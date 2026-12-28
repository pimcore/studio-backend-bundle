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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Gdpr\Provider;

use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\MappedParameter\FilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Gdpr\Provider\PimcoreUserProvider;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
final class PimcoreUserProviderTest extends Unit
{
    private ?KernelInterface $previousKernel = null;

    /** @var string[] */
    private array $executedSql = [];

    protected function _before(): void
    {
        $this->previousKernel = Pimcore::getKernel();

        $this->executedSql = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql): array {
                $this->executedSql[] = $sql;

                return [];
            }
        );
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('quote')->willReturnArgument(0);

        $container = new Container();
        $container->set('doctrine.dbal.default_connection', $connection);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        Pimcore::setKernel($kernel);
    }

    protected function _after(): void
    {
        // Pimcore::setKernel() does not take null and the suite is shuffled, so put the previous
        // kernel back (also when there was none) the only way there is.
        (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(null, $this->previousKernel);
    }

    public function testExportContainsNoCredentialMaterial(): void
    {
        $target = $this->createTarget(false);
        $data = $this->createProvider($target, true)->getSingleItemForDownload(5);

        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('passwordRecoveryToken', $data);
        $this->assertStringNotContainsString('TOTPSECRETVALUE', json_encode($data));
        $this->assertStringNotContainsString('RECOVERYTOKENVALUE', json_encode($data));
    }

    public function testExportKeepsTheNonSecretTwoFactorSettings(): void
    {
        $target = $this->createTarget(false);
        $data = $this->createProvider($target, true)->getSingleItemForDownload(5);

        $this->assertArrayHasKey('twoFactorAuthentication', $data);
        $this->assertEqualsCanonicalizing(
            ['enabled', 'required', 'type'],
            array_keys($data['twoFactorAuthentication'])
        );
        $this->assertEquals(
            ['enabled' => true, 'required' => true, 'type' => 'google'],
            $data['twoFactorAuthentication']
        );
    }

    public function testExportKeepsPersonalData(): void
    {
        $target = $this->createTarget(false);
        $data = $this->createProvider($target, true)->getSingleItemForDownload(5);

        $this->assertSame('target', $data['name']);
        $this->assertSame('target@example.test', $data['email']);
        $this->assertArrayHasKey('versions', $data);
        $this->assertArrayHasKey('usageLog', $data);
    }

    public function testNonAdminCannotExportAdmin(): void
    {
        $target = $this->createTarget(true);

        $this->expectException(ForbiddenException::class);
        $this->createProvider($target, false)->getSingleItemForDownload(5);
    }

    public function testNonAdminCanExportNonAdmin(): void
    {
        $target = $this->createTarget(false);
        $data = $this->createProvider($target, false)->getSingleItemForDownload(5);

        $this->assertSame('target', $data['name']);
        $this->assertArrayNotHasKey('passwordRecoveryToken', $data);
    }

    public function testAdminCanExportAdmin(): void
    {
        $target = $this->createTarget(true);
        $data = $this->createProvider($target, true)->getSingleItemForDownload(5);

        $this->assertSame('target', $data['name']);
        $this->assertArrayNotHasKey('passwordRecoveryToken', $data);
    }

    public function testUnknownIdThrowsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->createProvider(null, true)->getSingleItemForDownload(999);
    }

    public function testSearchExcludesAdminsForNonAdminCaller(): void
    {
        $this->createProvider(null, false)->findData(new FilterParameter());

        $this->assertNotEmpty($this->executedSql);
        $this->assertMatchesRegularExpression('/admin.{0,2}\s*=\s*0/', $this->executedSql[0]);
    }

    public function testSearchDoesNotRestrictAdminCaller(): void
    {
        $this->createProvider(null, true)->findData(new FilterParameter());

        $this->assertNotEmpty($this->executedSql);
        $this->assertDoesNotMatchRegularExpression('/admin.{0,2}\s*=\s*0/', $this->executedSql[0]);
    }

    private function createTarget(bool $admin): User
    {
        $user = new User();
        $user->setName('target');
        $user->setEmail('target@example.test');
        $user->setAdmin($admin);
        $user->setPassword('hashed-password-value');
        $user->setPasswordRecoveryToken('RECOVERYTOKENVALUE');
        $user->setTwoFactorAuthentication([
            'required' => true,
            'enabled' => true,
            'secret' => 'TOTPSECRETVALUE',
            'type' => 'google',
        ]);

        return $user;
    }

    private function createProvider(?User $target, bool $currentIsAdmin): PimcoreUserProvider
    {
        $current = new User();
        $current->setName('current');
        $current->setAdmin($currentIsAdmin);

        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($current);

        $resolver = $this->createMock(UserResolverInterface::class);
        $resolver->method('getById')->willReturn($target);

        return new PimcoreUserProvider(sys_get_temp_dir() . '/nonexistent-gdpr-logs', $security, $resolver);
    }
}

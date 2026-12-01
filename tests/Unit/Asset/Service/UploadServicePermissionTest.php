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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Asset\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\AssetServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Asset\Folder;
use Pimcore\Model\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * @internal
 */
final class UploadServicePermissionTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testValidateParentChecksCreateForTheGivenUser(): void
    {
        $user = new User();
        // Without a user the permission falls back to "allowed" (worker without security token)
        $folder = $this->makeEmpty(Folder::class, [
            'getId' => 6,
            'isAllowed' => static fn (string $type, $u = null): bool => $u === null,
        ]);

        $this->expectException(ForbiddenException::class);
        $this->getService($folder)->validateParent($user, 6);
    }

    /**
     * @throws Exception
     */
    public function testValidateParentReturnsFolderWhenUserMayCreate(): void
    {
        $user = new User();
        $folder = $this->makeEmpty(Folder::class, [
            'isAllowed' => static fn (string $type, $u = null): bool => $u === $user,
        ]);

        $this->assertSame($folder, $this->getService($folder)->validateParent($user, 6));
    }

    /**
     * @throws Exception
     */
    public function testUploadParentFolderChecksCreateOnFolderWithNormalizedKey(): void
    {
        $user = new User();
        $root = $this->makeEmpty(Folder::class, [
            'getId' => 2,
            'getRealFullPath' => '/public',
            'isAllowed' => true,
        ]);
        $locked = $this->makeEmpty(Folder::class, [
            'getId' => 6,
            'isAllowed' => false,
        ]);
        $created = false;
        $assetResolver = $this->makeEmpty(AssetResolverInterface::class, [
            'getByPath' => static fn (string $path) => $path === '/public/restricted-folder' ? $locked : null,
        ]);
        $assetServiceResolver = $this->makeEmpty(AssetServiceResolverInterface::class, [
            'createFolderByPath' => function () use (&$created) {
                $created = true;

                return $this->makeEmpty(Folder::class, ['getId' => 99]);
            },
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getValidKey' => static fn (string $key): string => str_replace('?', '-', $key),
        ]);

        $service = $this->getService($root, $assetResolver, $assetServiceResolver, $serviceResolver);

        try {
            $service->uploadParentFolder('restricted?folder/file.jpg', 2, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($created);
        }
    }

    /**
     * @throws Exception
     */
    public function testUploadParentFolderDeniesWhenDeepestExistingNestedFolderForbidsCreate(): void
    {
        $user = new User();
        $root = $this->makeEmpty(Folder::class, [
            'getId' => 2,
            'getRealFullPath' => '/public',
            'isAllowed' => true,
        ]);
        $approved = $this->makeEmpty(Folder::class, ['getId' => 6, 'isAllowed' => true]);
        $locked = $this->makeEmpty(Folder::class, [
            'getId' => 7,
            'isAllowed' => static fn (string $type, $u = null): bool => $u === null,
        ]);
        $created = false;
        $assetResolver = $this->makeEmpty(AssetResolverInterface::class, [
            'getByPath' => static fn (string $path) => match ($path) {
                '/public/approved' => $approved,
                '/public/approved/locked' => $locked,
                default => null,
            },
        ]);
        $assetServiceResolver = $this->makeEmpty(AssetServiceResolverInterface::class, [
            'createFolderByPath' => function () use (&$created) {
                $created = true;

                return $this->makeEmpty(Folder::class, ['getId' => 99]);
            },
        ]);

        $service = $this->getService($root, $assetResolver, $assetServiceResolver);

        try {
            $service->uploadParentFolder('approved/locked/new/file.jpg', 2, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($created);
        }
    }

    /**
     * @throws Exception
     */
    public function testUploadParentFolderChecksFolderBehindSegmentNormalizedToEmptyKey(): void
    {
        $user = new User();
        $root = $this->makeEmpty(Folder::class, [
            'getId' => 2,
            'getRealFullPath' => '/public',
            'isAllowed' => true,
        ]);
        $approved = $this->makeEmpty(Folder::class, ['getId' => 6, 'isAllowed' => true]);
        $locked = $this->makeEmpty(Folder::class, [
            'getId' => 7,
            'isAllowed' => static fn (string $type, $u = null): bool => $u === null,
        ]);
        $created = false;
        $assetResolver = $this->makeEmpty(AssetResolverInterface::class, [
            'getByPath' => static fn (string $path) => match ($path) {
                '/public/approved' => $approved,
                '/public/approved/locked' => $locked,
                default => null,
            },
        ]);
        $assetServiceResolver = $this->makeEmpty(AssetServiceResolverInterface::class, [
            'createFolderByPath' => function () use (&$created) {
                $created = true;

                return $this->makeEmpty(Folder::class, ['getId' => 99]);
            },
        ]);
        $serviceResolver = $this->makeEmpty(ServiceResolverInterface::class, [
            'getValidKey' => static fn (string $key): string => $key === '..' ? '' : $key,
        ]);

        $service = $this->getService($root, $assetResolver, $assetServiceResolver, $serviceResolver);

        try {
            $service->uploadParentFolder('approved/../locked/new/file.jpg', 2, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($created);
        }
    }

    /**
     * @throws Exception
     */
    public function testUploadParentFolderCreatesFoldersWhenDeepestExistingFolderAllowsCreate(): void
    {
        $user = new User();
        $root = $this->makeEmpty(Folder::class, [
            'getId' => 2,
            'getRealFullPath' => '/public',
            'isAllowed' => true,
        ]);
        $existing = $this->makeEmpty(Folder::class, [
            'getId' => 6,
            'isAllowed' => static fn (string $type, $u = null): bool => $u === $user,
        ]);
        $createdPath = null;
        $assetResolver = $this->makeEmpty(AssetResolverInterface::class, [
            'getByPath' => static fn (string $path) => $path === '/public/approved' ? $existing : null,
        ]);
        $assetServiceResolver = $this->makeEmpty(AssetServiceResolverInterface::class, [
            'createFolderByPath' => function (string $path) use (&$createdPath) {
                $createdPath = $path;

                return $this->makeEmpty(Folder::class, ['getId' => 99]);
            },
        ]);

        $service = $this->getService($root, $assetResolver, $assetServiceResolver);

        $this->assertSame(99, $service->uploadParentFolder('approved/new/file.jpg', 2, $user));
        $this->assertSame('/public/approved/new', $createdPath);
    }

    /**
     * @throws Exception
     */
    public function testReplaceAssetBinaryChecksPublishForTheGivenUser(): void
    {
        $user = new User();
        $checked = [];
        // Without a user the permission falls back to "allowed" (worker without security token)
        $asset = $this->makeEmpty(Folder::class, [
            'getId' => 6,
            'isAllowed' => static function (string $type, $u = null) use (&$checked): bool {
                $checked[] = [$type, $u];

                return $u === null;
            },
        ]);
        $file = $this->makeEmpty(UploadedFile::class);

        try {
            $this->getService($asset)->replaceAssetBinary(6, $file, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame([[ElementPermissions::PUBLISH_PERMISSION, $user]], $checked);
        }
    }

    /**
     * @throws Exception
     */
    public function testReplaceAssetBinaryContinuesWhenUserMayPublish(): void
    {
        $user = new User();
        $checked = [];
        $asset = $this->makeEmpty(Folder::class, [
            'getId' => 6,
            'isAllowed' => static function (string $type, $u = null) use (&$checked, $user): bool {
                $checked[] = [$type, $u];

                return $u === $user;
            },
        ]);
        // No uploaded file on disk, so the replacement stops right after the permission check
        $file = $this->makeEmpty(UploadedFile::class, ['getRealPath' => '/nonexistent/upload']);

        try {
            $this->getService($asset)->replaceAssetBinary(6, $file, $user);
            $this->fail('Expected EnvironmentException');
        } catch (EnvironmentException) {
            $this->assertSame([[ElementPermissions::PUBLISH_PERMISSION, $user]], $checked);
        }
    }

    /**
     * @throws Exception
     */
    private function getService(
        Folder $folder,
        ?AssetResolverInterface $assetResolver = null,
        ?AssetServiceResolverInterface $assetServiceResolver = null,
        ?ServiceResolverInterface $serviceResolver = null,
    ): UploadService {
        return new UploadService(
            $this->makeEmpty(AssetServiceInterface::class, [
                'getAssetElement' => $folder,
            ]),
            $assetResolver ?? $this->makeEmpty(AssetResolverInterface::class),
            $assetServiceResolver ?? $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $serviceResolver ?? $this->makeEmpty(ServiceResolverInterface::class, [
                'getValidKey' => static fn (string $key): string => $key,
            ]),
            $this->makeEmpty(StorageServiceInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
        );
    }
}

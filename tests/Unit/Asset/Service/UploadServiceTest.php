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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Model\Asset\Folder;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class UploadServiceTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testValidateParentChecksCreateForTheGivenUser(): void
    {
        $user = $this->makeEmpty(UserInterface::class);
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
        $user = $this->makeEmpty(UserInterface::class);
        $folder = $this->makeEmpty(Folder::class, [
            'isAllowed' => static fn (string $type, $u = null): bool => $u === $user,
        ]);

        $this->assertSame($folder, $this->getService($folder)->validateParent($user, 6));
    }

    /**
     * @throws Exception
     */
    private function getService(Folder $folder): UploadService
    {
        return new UploadService(
            $this->makeEmpty(AssetServiceInterface::class, [
                'getAssetElement' => $folder,
            ]),
            $this->makeEmpty(AssetResolverInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(StorageServiceInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class),
        );
    }
}

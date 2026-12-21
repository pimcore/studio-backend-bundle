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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service\ExecutionEngine;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\ExecutionEngine\CloneService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use Throwable;

/**
 * @internal
 */
final class CloneServiceTest extends Unit
{
    private const int ORIGINAL_PARENT_ID = 10;

    private const int NEW_PARENT_ID = 20;

    /**
     * @dataProvider clonePathProvider
     *
     * @throws Exception
     */
    public function testGetNewCloneTargetResolvesThePathInsideTheClone(
        string $originalParentPath,
        string $newParentPath,
        string $sourceRealPath,
        string $expectedLookupPath
    ): void {
        $lookedUpPath = null;
        $service = $this->getCloneService(
            $originalParentPath,
            $newParentPath,
            $lookedUpPath
        );

        $service->getNewCloneTarget(
            $this->makeEmpty(UserInterface::class),
            $this->makeEmpty(DataObject::class, ['getRealPath' => $sourceRealPath]),
            self::ORIGINAL_PARENT_ID,
            self::NEW_PARENT_ID
        );

        $this->assertSame($expectedLookupPath, $lookedUpPath);
    }

    /**
     * @throws Exception
     */
    public function testCloneDataObjectChecksCreatePermissionForTheGivenUser(): void
    {
        $user = new User();
        $passedUser = null;
        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static function (string $type, ?User $checkedUser = null) use (&$passedUser): bool {
                $passedUser = $checkedUser;

                return $checkedUser === null;
            },
        ]);
        $service = $this->getCloneService('/a', '/b', $lookedUpPath);

        try {
            $service->cloneDataObject($this->makeEmpty(DataObject::class), $parent, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame($user, $passedUser);
        }
    }

    /**
     * @dataProvider publishStateProvider
     *
     * @throws Exception
     */
    public function testCloneDataObjectPublishStateDuringCopy(bool $canPublish, bool $expectedDuringCopy, bool $expectSetPublished): void
    {
        $published = true;
        $publishedDuringCopy = null;
        $setCalls = 0;
        $source = null;
        $source = $this->makeEmpty(Concrete::class, [
            'isPublished' => static function () use (&$published): bool {
                return $published;
            },
            'setPublished' => static function (bool $value) use (&$published, &$setCalls, &$source) {
                $setCalls++;
                $published = $value;

                return $source;
            },
            'getProperties' => static function () use (&$published, &$publishedDuringCopy): array {
                $publishedDuringCopy ??= $published;

                return [];
            },
        ]);
        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static fn (string $type, $u = null): bool => $type === 'create' || $canPublish,
        ]);
        $lookedUpPath = null;
        $service = $this->getCloneService('/a', '/b', $lookedUpPath);

        try {
            $service->cloneDataObject($source, $parent, new User());
        } catch (Throwable) {
            // core copy cannot finish without a kernel; only the state around it matters
            DataObject::setDisableDirtyDetection(false);
        }

        $this->assertSame($expectedDuringCopy, $publishedDuringCopy);
        $this->assertTrue($published, 'The source must stay published');
        $this->assertSame($expectSetPublished, $setCalls > 0);
    }

    /**
     * @return array<string, array{bool, bool, bool}>
     */
    public function publishStateProvider(): array
    {
        return [
            'user without publish' => [false, false, true],
            'user with publish' => [true, true, false],
        ];
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function clonePathProvider(): array
    {
        return [
            'direct child' => [
                '/source',
                '/target/source',
                '/source/',
                '/target/source',
            ],
            'nested sub folders' => [
                '/source',
                '/target/source',
                '/source/sub1/subsub1/deep1/',
                '/target/source/sub1/subsub1/deep1',
            ],
            'copy next to the source' => [
                '/source',
                '/source_copy',
                '/source/sub1/',
                '/source_copy/sub1',
            ],
            'parentheses and brackets in the names' => [
                '/Brand (2024)',
                '/target/Brand (2024)',
                '/Brand (2024)/Sub (a)/Deep [x]/',
                '/target/Brand (2024)/Sub (a)/Deep [x]',
            ],
            'at sign in the names' => [
                '/logo@2x',
                '/target/logo@2x',
                '/logo@2x/sub/',
                '/target/logo@2x/sub',
            ],
            'regex anchors and dots in the names' => [
                '/v1.0^final$',
                '/target/v1.0^final$',
                '/v1.0^final$/a.b/',
                '/target/v1.0^final$/a.b',
            ],
            'name repeated further down the tree' => [
                '/source',
                '/target/source',
                '/source/source/source/',
                '/target/source/source/source',
            ],
        ];
    }

    /**
     * @throws Exception
     */
    private function getCloneService(
        string $originalParentPath,
        string $newParentPath,
        ?string &$lookedUpPath
    ): CloneService {
        $elements = [
            self::ORIGINAL_PARENT_ID => $this->makeFolder($originalParentPath),
            self::NEW_PARENT_ID => $this->makeFolder($newParentPath),
        ];

        $elementService = $this->makeEmpty(DataObjectServiceInterface::class, [
            'getDataObjectElement' => static fn (UserInterface $user, int $id): DataObject => $elements[$id],
            'getDataObjectElementByPath' => function (UserInterface $user, string $path) use (&$lookedUpPath): DataObject {
                $lookedUpPath = $path;

                return $this->makeFolder($path);
            },
        ]);

        return new CloneService(
            $elementService,
            $this->makeEmpty(DataObjectSearchServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class)
        );
    }

    /**
     * @throws Exception
     */
    private function makeFolder(string $fullPath): Folder
    {
        return $this->makeEmpty(Folder::class, [
            'getRealFullPath' => $fullPath,
            'getFullPath' => $fullPath,
            '__toString' => $fullPath,
        ]);
    }
}

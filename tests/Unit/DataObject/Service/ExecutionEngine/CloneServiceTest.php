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
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DataObjectSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\DataObjectServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\ExecutionEngine\CloneService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\EnvironmentVariables;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use ReflectionProperty;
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
    public function testJobEnvironmentMapsTheOriginalRootToTheCopiedRoot(): void
    {
        $startedJob = null;
        $jobExecutionAgent = $this->makeEmpty(JobExecutionAgentInterface::class, [
            'startJobExecution' => static function (Job $job) use (&$startedJob): JobRun {
                $startedJob = $job;
                $jobRun = new JobRun(1);
                (new ReflectionProperty(JobRun::class, 'id'))->setValue($jobRun, 1);

                return $jobRun;
            },
        ]);
        $service = new CloneService(
            $this->makeEmpty(DataObjectServiceInterface::class),
            $this->makeEmpty(DataObjectSearchServiceInterface::class, ['getChildrenIds' => [11, 12]]),
            $jobExecutionAgent,
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(SynchronousProcessingServiceInterface::class)
        );

        (new ReflectionMethod($service, 'cloneChildrenWithExecutionEngine'))->invoke(
            $service,
            $this->makeEmpty(UserInterface::class, ['getId' => 1]),
            $this->makeEmpty(Folder::class, ['getId' => self::ORIGINAL_PARENT_ID, 'getRealFullPath' => '/source']),
            $this->makeEmpty(Folder::class, ['getId' => self::NEW_PARENT_ID]),
            true
        );

        // the root is copied before the job starts, so the job would not know it otherwise
        $this->assertInstanceOf(Job::class, $startedJob);
        $this->assertSame(
            [self::ORIGINAL_PARENT_ID => self::NEW_PARENT_ID],
            $startedJob->getEnvironmentData()[EnvironmentVariables::REWRITE_CONFIGURATION->value]
        );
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
     * @throws Exception
     */
    public function testCloneDataObjectIsForbiddenForAClassOutsideTheUserClassList(): void
    {
        $user = new User();
        $user->setClasses(['BODY']);
        $source = $this->makeEmpty(Concrete::class, ['getClassId' => 'CAR', 'isPublished' => false]);
        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static fn (string $type, ?User $u = null): bool => true,
        ]);
        $enabled = false;
        $processing = $this->makeEmpty(SynchronousProcessingServiceInterface::class, [
            'enable' => static function () use (&$enabled): void {
                $enabled = true;
            },
        ]);
        $service = new CloneService(
            $this->makeEmpty(DataObjectServiceInterface::class),
            $this->makeEmpty(DataObjectSearchServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $processing
        );

        try {
            $service->cloneDataObject($source, $parent, $user);
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertFalse($enabled, 'Nothing may be copied');
        } catch (Throwable) {
            $this->fail('The copy must be refused before it starts');
        }
    }

    /**
     * @throws Exception
     */
    public function testCloneDataObjectDoesNotRejectAllowedClassOrFolderSources(): void
    {
        $user = new User();
        $user->setClasses(['BODY']);
        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static fn (string $type, ?User $u = null): bool => true,
        ]);
        $sources = [
            $this->makeEmpty(Concrete::class, ['getClassId' => 'BODY', 'isPublished' => false]),
            $this->makeEmpty(Folder::class),
        ];

        foreach ($sources as $source) {
            $service = $this->getCloneService('/a', '/b', $lookedUpPath);

            try {
                $service->cloneDataObject($source, $parent, $user);
            } catch (ForbiddenException $exception) {
                $this->fail('Must not be forbidden: ' . $exception->getMessage());
            } catch (Throwable) {
                // core copy cannot finish without a kernel
                DataObject::setDisableDirtyDetection(false);
            }
        }
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider publishStateProvider
     *
     * @throws Exception
     */
    public function testCloneDataObjectNeverChangesTheLiveSource(bool $canPublish, bool $expectUnpublishedCopy): void
    {
        $source = new class() extends Concrete {
            /** @var array<int, array{bool, bool}> */
            public static array $seen = [];

            public static int $originalId = 0;

            public static int $setOnOriginal = 0;

            public bool $flag = true;

            public function isPublished(): bool
            {
                return $this->flag;
            }

            public function setPublished(bool $published): static
            {
                if (spl_object_id($this) === self::$originalId) {
                    self::$setOnOriginal++;
                }
                $this->flag = $published;

                return $this;
            }

            public function getProperties(): array
            {
                self::$seen[] = [spl_object_id($this) === self::$originalId, $this->flag];

                return [];
            }
        };
        $source::$seen = [];
        $source::$setOnOriginal = 0;
        $source::$originalId = spl_object_id($source);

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

        foreach ($source::$seen as [$isOriginal, $flag]) {
            if ($isOriginal) {
                $this->assertTrue($flag, 'The live source must never appear unpublished');
            }
        }
        $this->assertTrue($source->isPublished(), 'The source must stay published');
        $this->assertSame(0, $source::$setOnOriginal, 'The live source must not be modified');

        if ($expectUnpublishedCopy) {
            $copies = array_filter($source::$seen, static fn (array $e): bool => !$e[0]);
            $this->assertNotEmpty($copies, 'The copy must be handed to the core copy');
            foreach ($copies as [, $flag]) {
                $this->assertFalse($flag, 'The copy must be unpublished');
            }
        }
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public function publishStateProvider(): array
    {
        return [
            'user without publish' => [false, true],
            'user with publish' => [true, false],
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

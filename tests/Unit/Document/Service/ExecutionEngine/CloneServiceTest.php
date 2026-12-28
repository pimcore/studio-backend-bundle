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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service\ExecutionEngine;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\DocumentSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Model\CloneData;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\ExecutionEngine\CloneService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Util\EnvironmentVariables;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use Throwable;
use function spl_object_id;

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
            $this->makeEmpty(Document::class, ['getRealPath' => $sourceRealPath]),
            self::ORIGINAL_PARENT_ID,
            self::NEW_PARENT_ID
        );

        $this->assertSame($expectedLookupPath, $lookedUpPath);
    }

    /**
     * @throws Exception
     */
    public function testEnvironmentDataMapsTheOriginalRootToTheCopiedRoot(): void
    {
        $service = $this->getCloneService('/source', '/target/source', $lookedUpPath);
        $getEnvironmentData = new ReflectionMethod($service, 'getEnvironmentData');

        $environmentData = $getEnvironmentData->invoke(
            $service,
            $this->makeEmpty(Document::class, ['getId' => self::ORIGINAL_PARENT_ID]),
            $this->makeEmpty(Document::class, ['getId' => self::NEW_PARENT_ID]),
            new CloneData('fr', false, true)
        );

        // the root is copied before the job starts, so the job would not know it otherwise
        $this->assertSame(
            [self::ORIGINAL_PARENT_ID => self::NEW_PARENT_ID],
            $environmentData[EnvironmentVariables::REWRITE_CONFIGURATION->value]
        );
    }

    /**
     * @throws Exception
     */
    public function testCloneDocumentChecksCreateForTheGivenUser(): void
    {
        $user = new User();
        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static fn (string $type, $u = null): bool => $u === null,
        ]);
        $lookedUpPath = null;
        $service = $this->getCloneService('/a', '/b', $lookedUpPath);

        $thrown = null;

        try {
            $service->cloneDocument(
                $this->makeEmpty(Document::class),
                $parent,
                $user,
                new CloneData()
            );
        } catch (Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ForbiddenException::class, $thrown);
    }

    /**
     * @dataProvider publishStateProvider
     *
     * @throws Exception
     */
    public function testCloneDocumentNeverChangesTheLiveSource(bool $canPublish, bool $expectUnpublishedCopy): void
    {
        $source = new class() extends Page {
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
        // preset so core's getEditables() does not need a database/kernel
        $source->setEditables([]);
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
            $service->cloneDocument($source, $parent, new User(), new CloneData());
        } catch (Throwable) {
            // core copy cannot finish without a kernel; only the state around it matters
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
     * @throws Exception
     */
    public function testCloneDocumentKeepsPublishedStateOfFolders(): void
    {
        $source = new class() extends Folder {
            /** @var array<int, bool> */
            public static array $seen = [];

            public static int $setPublishedFalse = 0;

            public bool $flag = true;

            public function isPublished(): bool
            {
                return $this->flag;
            }

            public function setPublished(bool $published): static
            {
                if (!$published) {
                    self::$setPublishedFalse++;
                }
                $this->flag = $published;

                return $this;
            }

            public function getProperties(): array
            {
                self::$seen[] = $this->flag;

                return [];
            }
        };
        $source::$seen = [];
        $source::$setPublishedFalse = 0;

        $parent = $this->makeEmpty(Folder::class, [
            'getId' => 5,
            'isAllowed' => static fn (string $type, $u = null): bool => $type === 'create',
        ]);
        $lookedUpPath = null;
        $service = $this->getCloneService('/a', '/b', $lookedUpPath);

        try {
            $service->cloneDocument($source, $parent, new User(), new CloneData());
        } catch (Throwable) {
            // core copy cannot finish without a kernel
        }

        $this->assertSame(0, $source::$setPublishedFalse, 'A folder must not be unpublished');
        $this->assertTrue($source->isPublished());
        foreach ($source::$seen as $flag) {
            $this->assertTrue($flag, 'The folder copy must keep its published state');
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

        $elementService = $this->makeEmpty(DocumentServiceInterface::class, [
            'getDocumentElement' => static fn (UserInterface $user, int $id): Document => $elements[$id],
            'getDocumentElementByPath' => function (UserInterface $user, string $path) use (&$lookedUpPath): Document {
                $lookedUpPath = $path;

                return $this->makeFolder($path);
            },
        ]);

        return new CloneService(
            $elementService,
            $this->makeEmpty(DocumentSearchServiceInterface::class),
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

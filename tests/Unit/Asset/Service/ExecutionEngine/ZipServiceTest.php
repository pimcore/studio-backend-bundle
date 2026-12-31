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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Asset\Service\ExecutionEngine;

use Codeception\Test\Unit;
use League\Flysystem\FilesystemOperator;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\GenericExecutionEngineBundle\Model\Job;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\ExecutionEngine\ZipService;
use Pimcore\Bundle\StudioBackendBundle\Asset\Service\UploadServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Grid\GridSearchInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Service\AssetSearchServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\StorageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\UserInterface;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/**
 * @internal
 */
final class ZipServiceTest extends Unit
{
    private string $zipPath = '';

    /** @var string[] */
    private array $tempFiles = [];

    protected function _after(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }

        if ($this->zipPath !== '' && file_exists($this->zipPath)) {
            unlink($this->zipPath);
        }
    }

    public function testSameFilenameInDifferentFoldersWithCommonBasePath(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $asset1 = $this->createAssetMock('/parent/folder1/image.jpg');
        $asset2 = $this->createAssetMock('/parent/folder2/image.jpg');

        $service->addFile($archive, $asset1, '/parent');
        $service->addFile($archive, $asset2, '/parent');

        $entries = $this->getZipEntries($archive);

        $this->assertCount(2, $entries);
        $this->assertContains('folder1/image.jpg', $entries);
        $this->assertContains('folder2/image.jpg', $entries);
    }

    public function testRootBasePath(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $asset = $this->createAssetMock('/some/deep/path/file.txt');

        $service->addFile($archive, $asset, '/');

        $entries = $this->getZipEntries($archive);

        $this->assertCount(1, $entries);
        $this->assertContains('some/deep/path/file.txt', $entries);
    }

    public function testDirectParentBasePath(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $asset = $this->createAssetMock('/photos/vacation/beach.jpg');

        $service->addFile($archive, $asset, '/photos/vacation');

        $entries = $this->getZipEntries($archive);

        $this->assertCount(1, $entries);
        $this->assertContains('beach.jpg', $entries);
    }

    public function testDefaultBasePathBehavesAsRoot(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $asset = $this->createAssetMock('/folder/file.txt');

        $service->addFile($archive, $asset);

        $entries = $this->getZipEntries($archive);

        $this->assertCount(1, $entries);
        $this->assertContains('folder/file.txt', $entries);
    }

    public function testAddFileReturnsTrueForAssetWithBinary(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $added = $service->addFile($archive, $this->createAssetMock('/folder/file.txt'));

        $this->assertTrue($added);
    }

    public function testAddFileSkipsAssetWhoseBinaryIsMissingFromStorage(): void
    {
        $service = $this->createService();
        $archive = $this->createZipArchive();

        $missing = $this->createAssetMock('/folder/missing.txt', true);
        $present = $this->createAssetMock('/folder/present.txt');

        $this->assertFalse($service->addFile($archive, $missing));
        $this->assertTrue($service->addFile($archive, $present));

        $entries = $this->getZipEntries($archive);

        $this->assertSame(['folder/present.txt'], $entries);
    }

    public function testAddFileThrowsWhenArchiveInsertionFails(): void
    {
        $service = $this->createService();
        $archive = $this->makeEmpty(ZipArchive::class, ['addFile' => false]);

        $asset = $this->makeEmpty(Asset::class, [
            'getLocalFile' => '/nonexistent/pme/file.txt',
            'getRealFullPath' => '/folder/file.txt',
            'getId' => 1,
            'isStreamPlaceholder' => false,
        ]);

        $this->expectException(EnvironmentException::class);

        $service->addFile($archive, $asset);
    }

    public function testUploadZipAssetsUsesUniqueArchiveIdForUploadsToTheSameParentInTheSameSecond(): void
    {
        $jobs = [];
        $writtenFolders = [];
        $storage = $this->makeEmpty(FilesystemOperator::class, [
            'createDirectory' => static function (string $folder) use (&$writtenFolders): void {
                $writtenFolders[] = $folder;
            },
        ]);
        $agent = $this->makeEmpty(JobExecutionAgentInterface::class, [
            'startJobExecution' => function (Job $job) use (&$jobs): JobRun {
                $jobs[] = $job;

                return $this->makeEmpty(JobRun::class, ['getId' => 1]);
            },
        ]);
        $service = $this->createService($agent, $this->makeEmpty(StorageServiceInterface::class, [
            'getTempStorage' => $storage,
        ]));
        $user = $this->makeEmpty(UserInterface::class, ['getId' => 1]);

        $service->uploadZipAssets($user, $this->createUploadedZip(), 429);
        $service->uploadZipAssets($user, $this->createUploadedZip(), 429);

        $this->assertCount(2, $jobs);
        $firstId = $jobs[0]->getSelectedElements()[0]->getType();
        $secondId = $jobs[1]->getSelectedElements()[0]->getType();

        $this->assertNotSame($firstId, $secondId);
        $this->assertMatchesRegularExpression('/^429-[0-9a-f]{32}$/', $firstId);
        $this->assertMatchesRegularExpression('/^429-[0-9a-f]{32}$/', $secondId);
        $this->assertSame(['upload-zip-' . $firstId, 'upload-zip-' . $secondId], $writtenFolders);
    }

    public function testResolveCommonBasePathSingleFolder(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/photos/vacation']);
        $this->assertSame('/photos', $result);
    }

    public function testResolveCommonBasePathSingleRootChild(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/assets']);
        $this->assertSame('/', $result);
    }

    public function testResolveCommonBasePathTwoSiblingFolders(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/parent/folder1', '/parent/folder2']);
        $this->assertSame('/parent', $result);
    }

    public function testResolveCommonBasePathNestedFolders(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/a/b/c', '/a/b/d']);
        $this->assertSame('/a/b', $result);
    }

    public function testResolveCommonBasePathNoCommonPrefix(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/photos/vacation', '/documents/work']);
        $this->assertSame('/', $result);
    }

    public function testResolveCommonBasePathDeeplyNested(): void
    {
        $result = $this->invokeResolveCommonBasePath(['/a/b/c/d/e', '/a/b/c/d/f', '/a/b/c/x']);
        $this->assertSame('/a/b/c', $result);
    }

    /**
     * @param string[] $folderPaths
     */
    private function invokeResolveCommonBasePath(array $folderPaths): string
    {
        $service = $this->createService();
        $method = new ReflectionMethod(ZipService::class, 'resolveCommonBasePath');
        $method->setAccessible(true);

        return $method->invoke($service, $folderPaths);
    }

    private function createUploadedZip(): UploadedFile
    {
        $file = tempnam(sys_get_temp_dir(), 'upload_zip_test_');
        file_put_contents($file, 'zip content');
        $this->tempFiles[] = $file;

        return new UploadedFile($file, 'archive.zip', null, null, true);
    }

    private function createService(
        ?JobExecutionAgentInterface $agent = null,
        ?StorageServiceInterface $storageService = null
    ): ZipService {
        return new ZipService(
            $this->makeEmpty(AssetSearchServiceInterface::class),
            $agent ?? $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $storageService ?? $this->makeEmpty(StorageServiceInterface::class),
            $this->makeEmpty(UploadServiceInterface::class),
            $this->makeEmpty(GridSearchInterface::class),
            [],
        );
    }

    private function createZipArchive(): ZipArchive
    {
        $this->zipPath = tempnam(sys_get_temp_dir(), 'zip_test_') . '.zip';
        $archive = new ZipArchive();
        $archive->open($this->zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        return $archive;
    }

    private function createAssetMock(string $realFullPath, bool $isStreamPlaceholder = false): Asset
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'asset_test_');
        file_put_contents($tempFile, 'test content');
        $this->tempFiles[] = $tempFile;

        // Like core, the flag is only valid once the file was read: checking it earlier must not skip the asset
        $fileWasRead = false;

        return $this->makeEmpty(Asset::class, [
            'getLocalFile' => static function () use (&$fileWasRead, $tempFile): string {
                $fileWasRead = true;

                return $tempFile;
            },
            'getRealFullPath' => $realFullPath,
            'isStreamPlaceholder' => static function () use (&$fileWasRead, $isStreamPlaceholder): bool {
                return $fileWasRead && $isStreamPlaceholder;
            },
        ]);
    }

    /**
     * @return string[]
     */
    private function getZipEntries(ZipArchive $archive): array
    {
        $archive->close();

        $readArchive = new ZipArchive();
        $readArchive->open($this->zipPath, ZipArchive::RDONLY);

        $entries = [];
        for ($i = 0; $i < $readArchive->numFiles; $i++) {
            $entries[] = $readArchive->getNameIndex($i);
        }

        $readArchive->close();

        return $entries;
    }
}

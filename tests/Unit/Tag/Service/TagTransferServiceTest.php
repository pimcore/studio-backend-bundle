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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Tag\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Tag\Event\TagImportResultEvent;
use Pimcore\Bundle\StudioBackendBundle\Tag\MappedParameter\CreateTagParameters;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagRecord;
use Pimcore\Bundle\StudioBackendBundle\Tag\Repository\TagRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagFileCodec;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagTransferService;
use Pimcore\Model\Element\Tag;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use function json_decode;
use function json_encode;
use function strlen;

/**
 * @internal
 */
final class TagTransferServiceTest extends Unit
{
    private TagRepositoryInterface&MockObject $tagRepository;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    /**
     * Tags the repository holds, by id; addTag() adds to it.
     *
     * @var array<int, TagRecord>
     */
    private array $stored = [];

    /**
     * Tags created by addTag(), in call order.
     *
     * @var array<int, TagRecord>
     */
    private array $created = [];

    private int $nextId = 100;

    protected function setUp(): void
    {
        $this->tagRepository = $this->createMock(TagRepositoryInterface::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->tagRepository->method('getTagRecords')->willReturnCallback(fn (): array => $this->stored);
        $this->tagRepository->method('addTag')->willReturnCallback(
            function (CreateTagParameters $parameters): Tag {
                $record = new TagRecord($this->nextId++, $parameters->getParentId(), $parameters->getName());
                $this->stored[$record->getId()] = $record;
                $this->created[] = $record;

                return (new Tag())->setId($record->getId());
            }
        );
    }

    public function testExportsAllTagsAsNestedTreeInTheOrderOfTheRepository(): void
    {
        $this->store(
            new TagRecord(1, 0, 'Colors'),
            new TagRecord(3, 2, 'dark red'),
            new TagRecord(5, 99, 'Orphan'),
            new TagRecord(2, 1, 'red'),
            new TagRecord(4, 0, 'Sizes'),
        );

        $export = $this->service()->exportTags();

        $this->assertSame('tags_export.json', $export->getFileName());
        $this->assertSame(
            [
                ['name' => 'Colors', 'children' => [
                    ['name' => 'red', 'children' => [['name' => 'dark red', 'children' => []]]],
                ]],
                // shown as a root in the tag tree, so exported as one
                ['name' => 'Orphan', 'children' => []],
                ['name' => 'Sizes', 'children' => []],
            ],
            json_decode($export->getJson(), true, 512, JSON_THROW_ON_ERROR)['tags']
        );
    }

    public function testExportsEmptyTree(): void
    {
        $this->assertSame(
            ['type' => 'pimcore-tags', 'version' => 1, 'tags' => []],
            json_decode($this->service()->exportTags()->getJson(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testImportIntoEmptyTreeCreatesEveryTagUnderItsParent(): void
    {
        $result = $this->service()->importTags($this->file([
            ['name' => 'Colors', 'children' => [['name' => 'red', 'children' => [['name' => 'dark red']]]]],
            ['name' => 'Sizes'],
        ]));

        $this->assertSame(4, $result->getCreated());
        $this->assertSame(0, $result->getExisting());
        $this->assertEqualsCanonicalizing(
            ['/Colors', '/Colors/red', '/Colors/red/dark red', '/Sizes'],
            $this->createdPaths()
        );
    }

    public function testImportCreatesOnlyTheMissingTags(): void
    {
        $this->store(new TagRecord(1, 0, 'Colors'), new TagRecord(2, 1, 'red'), new TagRecord(3, 0, 'Unrelated'));

        $result = $this->service()->importTags($this->file([
            ['name' => 'Colors', 'children' => [
                ['name' => 'red', 'children' => [['name' => 'dark red']]],
                ['name' => 'blue'],
            ]],
            ['name' => 'Sizes'],
        ]));

        $this->assertSame(3, $result->getCreated());
        $this->assertSame(2, $result->getExisting());
        $this->assertEqualsCanonicalizing(
            ['/Colors/red/dark red', '/Colors/blue', '/Sizes'],
            $this->createdPaths()
        );
    }

    public function testImportingTheSameFileTwiceCreatesNothingTheSecondTime(): void
    {
        $file = $this->file([
            ['name' => 'Colors', 'children' => [['name' => 'red'], ['name' => 'blue']]],
            ['name' => 'Sizes'],
        ]);
        $this->service()->importTags($file);
        $this->created = [];

        $result = $this->service()->importTags($file);

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(4, $result->getExisting());
        $this->assertSame([], $this->created);
    }

    public function testImportingTheOwnExportCreatesNothing(): void
    {
        $this->store(new TagRecord(1, 0, 'Colors'), new TagRecord(2, 1, 'red'), new TagRecord(3, 2, 'dark red'));
        $service = $this->service();

        $result = $service->importTags($this->upload($service->exportTags()->getJson()));

        $this->assertSame(0, $result->getCreated());
        $this->assertSame(3, $result->getExisting());
    }

    public function testMatchesNamesCaseSensitiveUnderTheSameParentOnly(): void
    {
        $this->store(new TagRecord(1, 0, 'Colors'), new TagRecord(2, 1, 'red'));

        $result = $this->service()->importTags($this->file([['name' => 'red'], ['name' => 'colors']]));

        $this->assertSame(2, $result->getCreated());
        $this->assertEqualsCanonicalizing(['/red', '/colors'], $this->createdPaths());
    }

    public function testMatchesNameThatDiffersOnlyByTrailingSpacesAsTheDatabaseDoes(): void
    {
        $this->store(new TagRecord(1, 0, 'red '));

        $result = $this->service()->importTags($this->file([['name' => 'red', 'children' => [['name' => 'dark']]]]));

        $this->assertSame(1, $result->getExisting());
        $this->assertSame(['/red /dark'], $this->createdPaths());
    }

    public function testCreatesOrphanOfTheExportAsRealRoot(): void
    {
        $this->store(new TagRecord(5, 99, 'Orphan'));

        $result = $this->service()->importTags($this->file([['name' => 'Orphan']]));

        $this->assertSame(1, $result->getCreated());
        $this->assertSame(0, $this->created[0]->getParentId());
    }

    public function testRefusedFileWritesNothing(): void
    {
        $this->tagRepository->expects($this->never())->method('addTag');

        $this->expectException(InvalidArgumentException::class);

        $this->service()->importTags($this->file([
            ['name' => 'Colors', 'children' => [['name' => 'red']]],
            ['name' => 'Sizes', 'children' => [['name' => 'S'], ['name' => '']]],
        ]));
    }

    public function testRefusesTooLargeFileBeforeReadingIt(): void
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('getSize')->willReturn(10 * 1024 * 1024 + 1);
        $file->expects($this->never())->method('getContent');
        $this->tagRepository->expects($this->never())->method('addTag');

        $this->expectException(MaxFileSizeExceededException::class);

        $this->service()->importTags($file);
    }

    public function testFailedSaveStopsTheImportAndKeepsWhatWasCreated(): void
    {
        $repository = $this->createMock(TagRepositoryInterface::class);
        $repository->method('getTagRecords')->willReturn([]);
        $calls = 0;
        $repository->expects($this->exactly(2))->method('addTag')->willReturnCallback(
            static function () use (&$calls): Tag {
                if (++$calls === 2) {
                    throw new Exception('Data too long for column');
                }

                return (new Tag())->setId($calls);
            }
        );
        $service = new TagTransferService($repository, new TagFileCodec(), $this->eventDispatcher);

        $this->expectException(ElementSavingFailedException::class);
        $this->expectExceptionMessage('after 1 new tag(s)');

        $service->importTags($this->file([['name' => 'Colors', 'children' => [['name' => 'red']]], ['name' => 'X']]));
    }

    public function testFailedSaveNamesTheTagButNotTheDatabaseMessage(): void
    {
        $databaseError = new PDOException('SQLSTATE[22001]: INSERT INTO tags (name) VALUES (?)');
        $repository = $this->createMock(TagRepositoryInterface::class);
        $repository->method('getTagRecords')->willReturn([]);
        $repository->method('addTag')->willThrowException($databaseError);
        $service = new TagTransferService($repository, new TagFileCodec(), $this->eventDispatcher);

        try {
            $service->importTags($this->file([['name' => 'Colors']]));
            $this->fail('The failed save must stop the import.');
        } catch (ElementSavingFailedException $e) {
            $this->assertStringContainsString('after 0 new tag(s)', $e->getMessage());
            $this->assertStringContainsString('"Colors"', $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
            $this->assertSame($databaseError, $e->getPrevious());
        }
    }

    public function testImportResultPassesThroughItsPreResponseEvent(): void
    {
        $this->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->callback(
                    static fn (TagImportResultEvent $event): bool => $event->getTagImportResult()->getCreated() === 1
                ),
                TagImportResultEvent::EVENT_NAME
            )
            ->willReturnArgument(0);

        $this->service()->importTags($this->file([['name' => 'Colors']]));
    }

    private function service(): TagTransferService
    {
        return new TagTransferService($this->tagRepository, new TagFileCodec(), $this->eventDispatcher);
    }

    private function store(TagRecord ...$records): void
    {
        foreach ($records as $record) {
            $this->stored[$record->getId()] = $record;
        }
    }

    /**
     * @return array<int, string> the name paths of the created tags
     */
    private function createdPaths(): array
    {
        $paths = [];
        foreach ($this->created as $record) {
            $path = '/' . $record->getName();
            for ($parentId = $record->getParentId(); $parentId !== 0; $parentId = $parent->getParentId()) {
                $parent = $this->stored[$parentId];
                $path = '/' . $parent->getName() . $path;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * @param array<int, mixed> $tags
     */
    private function file(array $tags): UploadedFile
    {
        return $this->upload(
            json_encode(['type' => 'pimcore-tags', 'version' => 1, 'tags' => $tags], JSON_THROW_ON_ERROR)
        );
    }

    private function upload(string $content): UploadedFile
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('getSize')->willReturn(strlen($content));
        $file->method('getContent')->willReturn($content);

        return $file;
    }
}

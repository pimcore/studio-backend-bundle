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

namespace Pimcore\Bundle\StudioBackendBundle\Tag\Service;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\OpenApi\Schema\JsonExport;
use Pimcore\Bundle\StudioBackendBundle\Tag\Event\TagImportResultEvent;
use Pimcore\Bundle\StudioBackendBundle\Tag\MappedParameter\CreateTagParameters;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagRecord;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagTreeNode;
use Pimcore\Bundle\StudioBackendBundle\Tag\Repository\TagRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Tag\Schema\TagImportResult;
use Pimcore\Bundle\StudioBackendBundle\Tag\Util\TagNameKey;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use function array_key_exists;
use function array_map;
use function array_pop;
use function sprintf;

/**
 * @internal
 */
final readonly class TagTransferService implements TagTransferServiceInterface
{
    use DatabaseErrorTrait;

    private const string EXPORT_FILE_NAME = 'tags_export.json';

    public function __construct(
        private TagRepositoryInterface $tagRepository,
        private TagFileCodecInterface $tagFileCodec,
        private EventDispatcherInterface $eventDispatcher
    ) {
    }

    public function exportTags(): JsonExport
    {
        $records = $this->tagRepository->getTagRecords();
        $ids = [];
        foreach ($records as $record) {
            $ids[$record->getId()] = true;
        }

        // A tag whose parent is missing is shown as a root in the tag tree, so it is exported as one.
        $roots = [];
        $childrenByParent = [];
        foreach ($records as $record) {
            if ($record->getParentId() === 0 || !array_key_exists($record->getParentId(), $ids)) {
                $roots[] = $record;

                continue;
            }
            $childrenByParent[$record->getParentId()][] = $record;
        }

        return new JsonExport(
            $this->tagFileCodec->encode($this->buildTree($roots, $childrenByParent)),
            self::EXPORT_FILE_NAME
        );
    }

    public function importTags(UploadedFile $file): TagImportResult
    {
        // Checked here as well as in the codec, so that a file that is too large is never read into memory.
        if ($file->getSize() > TagFileCodecInterface::MAX_FILE_SIZE) {
            throw new MaxFileSizeExceededException(TagFileCodecInterface::MAX_FILE_SIZE);
        }

        $tags = $this->tagFileCodec->decode($file->getContent());
        $existingIds = $this->indexExistingTags();
        $created = 0;
        $existing = 0;

        // parent id and the tags of the file to be found or created under it; a parent always comes before its children
        $pending = [[0, $tags]];
        while ($pending !== []) {
            [$parentId, $children] = array_pop($pending);
            foreach ($children as $tag) {
                $id = $existingIds[$parentId][TagNameKey::of($tag->getName())] ?? null;
                if ($id === null) {
                    $id = $this->createTag($parentId, $tag->getName(), $created);
                    $created++;
                } else {
                    $existing++;
                }

                if ($tag->getChildren() !== []) {
                    $pending[] = [$id, $tag->getChildren()];
                }
            }
        }

        $result = new TagImportResult($created, $existing);
        $this->eventDispatcher->dispatch(new TagImportResultEvent($result), TagImportResultEvent::EVENT_NAME);

        return $result;
    }

    /**
     * @param array<int, TagRecord> $records
     * @param array<int, array<int, TagRecord>> $childrenByParent
     *
     * @return array<int, TagTreeNode>
     */
    private function buildTree(array $records, array $childrenByParent): array
    {
        return array_map(
            fn (TagRecord $record): TagTreeNode => new TagTreeNode(
                $record->getName(),
                $this->buildTree($childrenByParent[$record->getId()] ?? [], $childrenByParent)
            ),
            $records
        );
    }

    /**
     * Only a tag with parent 0 counts as an existing root: a tag whose parent is missing does not sit at the root
     * of the database, and a root of the same name does not collide with it.
     *
     * @return array<int, array<string, int>> tag ids by parent id and name key
     */
    private function indexExistingTags(): array
    {
        $index = [];
        foreach ($this->tagRepository->getTagRecords() as $record) {
            $index[$record->getParentId()][TagNameKey::of($record->getName())] ??= $record->getId();
        }

        return $index;
    }

    /**
     * @param int $created tags created by this import so far
     *
     * @throws ElementSavingFailedException
     */
    private function createTag(int $parentId, string $name, int $created): int
    {
        try {
            $id = $this->tagRepository->addTag(new CreateTagParameters($parentId, $name))->getId();
        } catch (Exception $e) {
            throw new ElementSavingFailedException(
                null,
                sprintf('Tag import stopped after %d new tag(s): the tag "%s" could not be saved', $created, $name),
                $this->databaseCause($e)
            );
        }

        if ($id === null) {
            throw new ElementSavingFailedException(
                null,
                sprintf('Tag import stopped after %d new tag(s): the new tag "%s" has no id', $created, $name)
            );
        }

        return $id;
    }
}

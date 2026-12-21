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

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use JsonException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagTreeNode;
use Pimcore\Bundle\StudioBackendBundle\Tag\Util\TagNameKey;
use stdClass;
use function array_key_exists;
use function array_map;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function sprintf;
use function strip_tags;
use function strlen;
use function trim;

/**
 * @internal
 */
final readonly class TagFileCodec implements TagFileCodecInterface
{
    private const string TYPE = 'pimcore-tags';

    private const int VERSION = 1;

    private const int MAX_FILE_SIZE = 10 * 1024 * 1024;

    private const int MAX_TAGS = 10000;

    /**
     * The tags table keeps the ids of all ancestors in `idPath`, a varchar(190): "/" plus 11 characters per ancestor
     * for ids of up to 10 digits. 18 levels fit whatever the ids of the target instance are.
     */
    private const int MAX_DEPTH = 18;

    /**
     * Characters, not bytes: the name column is a varchar(255) in utf8mb4.
     */
    private const int MAX_NAME_LENGTH = 255;

    public function encode(array $tags): string
    {
        try {
            return json_encode(
                ['type' => self::TYPE, 'version' => self::VERSION, 'tags' => $this->normalize($tags)],
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Export data could not be encoded to JSON: ' . $e->getMessage(), $e);
        }
    }

    public function decode(string $json): array
    {
        if (strlen($json) > self::MAX_FILE_SIZE) {
            throw new MaxFileSizeExceededException(self::MAX_FILE_SIZE);
        }

        // Decoded without associative arrays, so a JSON object never passes as a list.
        try {
            $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Uploaded file is not valid JSON: ' . $e->getMessage(), $e);
        }

        if (!$data instanceof stdClass || ($data->type ?? null) !== self::TYPE) {
            throw new InvalidArgumentException(
                sprintf('Uploaded file is not a tag export: "type" must be "%s".', self::TYPE)
            );
        }

        if (($data->version ?? null) !== self::VERSION) {
            throw new InvalidArgumentException(
                sprintf('Unsupported tag export version: "version" must be %d.', self::VERSION)
            );
        }

        $count = 0;

        return $this->decodeTags($data->tags ?? null, 'tags', 1, $count);
    }

    /**
     * @param array<int, TagTreeNode> $tags
     *
     * @return array<int, array{name: string, children: array<int, mixed>}>
     */
    private function normalize(array $tags): array
    {
        return array_map(
            fn (TagTreeNode $tag): array => [
                'name' => $tag->getName(),
                'children' => $this->normalize($tag->getChildren()),
            ],
            $tags
        );
    }

    /**
     * @param int $depth level of the tags in the tree, 1 for the roots
     * @param int $count tags read so far in the whole file
     *
     * @throws InvalidArgumentException
     *
     * @return array<int, TagTreeNode>
     */
    private function decodeTags(mixed $items, string $path, int $depth, int &$count): array
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException(sprintf('Invalid value for "%s": expected a list of tags.', $path));
        }

        if ($items !== [] && $depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid value for "%s": tags must not be nested deeper than %d levels.',
                    $path,
                    self::MAX_DEPTH
                )
            );
        }

        $tags = [];
        $siblingKeys = [];

        foreach ($items as $index => $item) {
            $itemPath = sprintf('%s[%d]', $path, $index);

            if (++$count > self::MAX_TAGS) {
                throw new InvalidArgumentException(
                    sprintf('The file holds more than %d tags.', self::MAX_TAGS)
                );
            }

            if (!$item instanceof stdClass) {
                throw new InvalidArgumentException(sprintf('Invalid value for "%s": expected an object.', $itemPath));
            }

            $name = $this->decodeName($item->name ?? null, $itemPath . '.name');
            $key = TagNameKey::of($name);

            if (array_key_exists($key, $siblingKeys)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Invalid value for "%s": the tag "%s" is there twice under the same parent.',
                        $itemPath,
                        $name
                    )
                );
            }

            $siblingKeys[$key] = true;
            $tags[] = new TagTreeNode(
                $name,
                $this->decodeTags($item->children ?? [], $itemPath . '.children', $depth + 1, $count)
            );
        }

        return $tags;
    }

    /**
     * Refuses what saving the tag would refuse, so that the file is refused before the first tag is written.
     *
     * @throws InvalidArgumentException
     */
    private function decodeName(mixed $name, string $path): string
    {
        if (!is_string($name)) {
            throw new InvalidArgumentException(sprintf('Invalid value for "%s": expected a string.', $path));
        }

        if (trim(strip_tags($name)) === '') {
            throw new InvalidArgumentException(sprintf('Invalid value for "%s": a tag name must not be empty.', $path));
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid value for "%s": a tag name must not be longer than %d characters.',
                    $path,
                    self::MAX_NAME_LENGTH
                )
            );
        }

        return $name;
    }
}

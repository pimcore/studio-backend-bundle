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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\MaxFileSizeExceededException;
use Pimcore\Bundle\StudioBackendBundle\Tag\Model\TagTreeNode;
use Pimcore\Bundle\StudioBackendBundle\Tag\Service\TagFileCodec;
use function json_decode;
use function json_encode;
use function str_repeat;

/**
 * @internal
 */
final class TagFileCodecTest extends Unit
{
    private TagFileCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new TagFileCodec();
    }

    public function testEncodesNamesAndNestingWithTypeMarkerAndVersion(): void
    {
        $json = $this->codec->encode([
            new TagTreeNode('Colors', [new TagTreeNode('red/blue'), new TagTreeNode('Grün')]),
            new TagTreeNode('Sizes'),
        ]);

        $this->assertSame(
            [
                'type' => 'pimcore-tags',
                'version' => 1,
                'tags' => [
                    [
                        'name' => 'Colors',
                        'children' => [
                            ['name' => 'red/blue', 'children' => []],
                            ['name' => 'Grün', 'children' => []],
                        ],
                    ],
                    ['name' => 'Sizes', 'children' => []],
                ],
            ],
            json_decode($json, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testDecodesWhatItEncodes(): void
    {
        $tree = [
            new TagTreeNode('Colors', [new TagTreeNode('red', [new TagTreeNode('dark red')])]),
            new TagTreeNode('Sizes'),
        ];

        $this->assertEquals($tree, $this->codec->decode($this->codec->encode($tree)));
    }

    public function testTreatsMissingChildrenAsNone(): void
    {
        $this->assertEquals(
            [new TagTreeNode('Colors')],
            $this->codec->decode($this->file([['name' => 'Colors']]))
        );
    }

    public function testKeepsNamesThatDifferInCaseOrUnderDifferentParents(): void
    {
        $tags = [
            ['name' => 'red', 'children' => [['name' => 'red']]],
            ['name' => 'Red'],
        ];

        $this->assertCount(2, $this->codec->decode($this->file($tags)));
    }

    public function testAcceptsNameOf255MultiByteCharacters(): void
    {
        $name = str_repeat('ä', 255);

        $this->assertEquals([new TagTreeNode($name)], $this->codec->decode($this->file([['name' => $name]])));
    }

    public function testAcceptsNestingAtTheDepthLimit(): void
    {
        $this->assertCount(1, $this->codec->decode($this->file([$this->chain(18)])));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidFileProvider(): iterable
    {
        yield 'broken JSON' => ['{"type": "pimcore-tags",', 'not valid JSON'];
        yield 'JSON list' => ['[]', 'not a tag export'];
        yield 'class export' => ['{"type": "class", "version": 1, "tags": []}', 'not a tag export'];
        yield 'type missing' => ['{"version": 1, "tags": []}', 'not a tag export'];
        yield 'unsupported version' => ['{"type": "pimcore-tags", "version": 2, "tags": []}', 'version'];
        yield 'version as string' => ['{"type": "pimcore-tags", "version": "1", "tags": []}', 'version'];
        yield 'tags missing' => ['{"type": "pimcore-tags", "version": 1}', '"tags"'];
        yield 'tags as object' => ['{"type": "pimcore-tags", "version": 1, "tags": {}}', '"tags"'];
        yield 'tag as string' => ['{"type": "pimcore-tags", "version": 1, "tags": ["red"]}', 'tags[0]'];
        yield 'name missing' => ['{"type": "pimcore-tags", "version": 1, "tags": [{}]}', 'tags[0].name'];
        yield 'name as number' => ['{"type": "pimcore-tags", "version": 1, "tags": [{"name": 1}]}', 'tags[0].name'];
        yield 'children as object' => [
            '{"type": "pimcore-tags", "version": 1, "tags": [{"name": "a", "children": {}}]}',
            'tags[0].children',
        ];
    }

    /**
     * @dataProvider invalidFileProvider
     */
    public function testRefusesFileThatIsNoTagExport(string $json, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->codec->decode($json);
    }

    /**
     * @return iterable<string, array{array<int, mixed>, string}>
     */
    public static function invalidTagsProvider(): iterable
    {
        yield 'empty name' => [[['name' => '']], 'tags[0].name'];
        yield 'blank name' => [[['name' => '  ']], 'tags[0].name'];
        yield 'name of markup only' => [[['name' => '<b></b>']], 'tags[0].name'];
        yield 'name over 255 characters' => [[['name' => str_repeat('ä', 256)]], 'tags[0].name'];
        yield 'nested empty name' => [
            [['name' => 'a', 'children' => [['name' => 'b'], ['name' => '']]]],
            'tags[0].children[1].name',
        ];
        yield 'duplicate root' => [[['name' => 'red'], ['name' => 'red']], 'tags[1]'];
        yield 'duplicate child' => [
            [['name' => 'a', 'children' => [['name' => 'b'], ['name' => 'b']]]],
            'tags[0].children[1]',
        ];
        // The database's unique index ignores trailing spaces, so these would collide on save.
        yield 'duplicate by trailing space' => [[['name' => 'red'], ['name' => 'red  ']], 'tags[1]'];
    }

    /**
     * @dataProvider invalidTagsProvider
     *
     * @param array<int, mixed> $tags
     */
    public function testRefusesInvalidTags(array $tags, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->codec->decode($this->file($tags));
    }

    public function testRefusesNestingDeeperThanTheLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('18 levels');

        $this->codec->decode($this->file([$this->chain(19)]));
    }

    public function testRefusesMoreTagsThanTheLimit(): void
    {
        $tags = [];
        for ($i = 0; $i <= 10000; $i++) {
            $tags[] = ['name' => 'tag ' . $i];
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('10000 tags');

        $this->codec->decode($this->file($tags));
    }

    public function testAcceptsTagsUpToTheLimit(): void
    {
        $tags = [];
        for ($i = 0; $i < 10000; $i++) {
            $tags[] = ['name' => 'tag ' . $i];
        }

        $this->assertCount(10000, $this->codec->decode($this->file($tags)));
    }

    public function testRefusesFileLargerThanTheLimitBeforeDecodingIt(): void
    {
        $this->expectException(MaxFileSizeExceededException::class);

        $this->codec->decode(str_repeat(' ', 10 * 1024 * 1024 + 1));
    }

    /**
     * @param array<int, mixed> $tags
     */
    private function file(array $tags): string
    {
        return json_encode(['type' => 'pimcore-tags', 'version' => 1, 'tags' => $tags], JSON_THROW_ON_ERROR);
    }

    /**
     * A single tag with $depth - 1 levels of children below it.
     *
     * @return array<string, mixed>
     */
    private function chain(int $depth): array
    {
        $node = ['name' => 'level ' . $depth];
        for ($level = $depth - 1; $level >= 1; $level--) {
            $node = ['name' => 'level ' . $level, 'children' => [$node]];
        }

        return $node;
    }
}

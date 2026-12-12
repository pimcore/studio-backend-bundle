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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Transfer;

use const JSON_THROW_ON_ERROR;
use Codeception\Test\Unit;
use JsonException;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactFileReader;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactFileReaderEventInterface;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function str_repeat;

/**
 * The incremental reader is only right if what it hands back is what decoding the whole file would
 * have: every artifact below carries JSON syntax inside its string values, which is where a scanner
 * that counts braces without knowing strings goes wrong.
 *
 * @internal
 */
final class ArtifactFileReaderTest extends Unit
{
    /**
     * @dataProvider artifactProvider
     *
     * @param array<string, mixed> $artifact
     */
    public function testEachSectionReadsAsTheWholeFileDecodes(array $artifact): void
    {
        $path = ArtifactFile::write((string) json_encode($artifact, JSON_THROW_ON_ERROR));
        $expected = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $this->readAll($path));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function artifactProvider(): array
    {
        $hostile = [
            'braces' => '{ } [ ] } {',
            'quotes' => 'say "hello" and \'bye\'',
            'escaped quote' => '\\" still inside',
            'backslashes' => 'C:\\path\\to\\ and a trailing backslash\\',
            'unicode' => "\u{1F600} \u00e4 \\u0022 not a quote",
            'section name' => '"keys": [ {"identifier": "x"} ], "groups": []',
            'comma and colon' => 'a, b: c',
        ];

        return [
            'syntax inside values' => [[
                'store' => ['identifier' => 'S', 'name' => '} ]'],
                'keys' => [['identifier' => 'K', 'name' => 'k', 'description' => $hostile]],
                'groups' => [['identifier' => 'G', 'name' => $hostile['section name']]],
            ]],
            'an empty section' => [['store' => ['identifier' => 'S'], 'keys' => [], 'groups' => []]],
            'a section of one entry' => [['store' => [], 'keys' => [['identifier' => 'K']]]],
            'deeply nested definitions' => [[
                'store' => ['identifier' => 'S'],
                'keys' => [['identifier' => 'K', 'definition' => self::nest(60)]],
            ]],
            'scalars and nulls beside the sections' => [[
                'version' => 3,
                'note' => null,
                'flag' => true,
                'ratio' => 1.5,
                'keys' => [['identifier' => 'K', 'enabled' => false, 'sorter' => -2, 'ratio' => 0.25]],
            ]],
            'an entry larger than a read' => [[
                'keys' => [['identifier' => 'K', 'description' => str_repeat('x"}]', 40000)]],
            ]],
        ];
    }

    public function testASectionThatIsNotAnArrayIsAValueAndNotAnEntryList(): void
    {
        $events = [];

        foreach ((new ArtifactFileReader())->read(ArtifactFile::write('{"keys": {"a": 1}, "groups": []}')) as $event) {
            $events[] = [$event[0], $event[1]];
        }

        $this->assertSame([['keys', 'value'], ['groups', 'begin'], ['groups', 'end']], $events);
    }

    /**
     * @dataProvider brokenFileProvider
     */
    public function testAFileThatIsNotJsonIsRefused(string $json): void
    {
        $this->expectException(JsonException::class);

        $this->readAll(ArtifactFile::write($json));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function brokenFileProvider(): array
    {
        return [
            'empty' => [''],
            'cut short' => ['{"store": '],
            'unterminated string' => ['{"keys": [{"identifier": "K'],
            'unterminated array' => ['{"keys": [{"identifier": "K"}'],
            'a comma missing' => ['{"keys": [{"a": 1} {"b": 2}]}'],
            'a trailing comma' => ['{"keys": [{"a": 1},]}'],
            'trailing garbage' => ['{"keys": []} x'],
            'a member without a colon' => ['{"keys" []}'],
            'a broken entry' => ['{"keys": [{"a": }]}'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readAll(string $path): array
    {
        $document = [];

        foreach ((new ArtifactFileReader())->read($path) as [$member, $event, $value]) {
            match ($event) {
                ArtifactFileReaderEventInterface::VALUE => $document[$member] = $value,
                ArtifactFileReaderEventInterface::BEGIN => $document[$member] = [],
                ArtifactFileReaderEventInterface::ELEMENT => $document[$member][] = $value,
                default => null,
            };
        }

        return $document;
    }

    /**
     * @return array<string, mixed>
     */
    private static function nest(int $depth): array
    {
        $value = ['leaf' => '}{'];

        for ($i = 0; $i < $depth; ++$i) {
            $value = ['level' => $value, 'list' => [$value === [] ? 0 : 1]];
        }

        return $value;
    }
}

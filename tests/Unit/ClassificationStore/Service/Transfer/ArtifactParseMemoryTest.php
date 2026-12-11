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

use const STDERR;
use Codeception\Test\Unit;
use Generator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactEntryStoreInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactParser;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ArtifactTargetMatcher;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\InMemoryKeyLocalizationResolver;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use function fclose;
use function fopen;
use function fwrite;
use function getenv;
use function json_encode;
use function memory_get_peak_usage;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The measurement behind the claim that an apply's peak does not follow the artifact: a file of N
 * and of 4N entries is read through a spill that keeps nothing, and a walk of as many target rows is
 * matched against it a chunk at a time. What is left in PHP is a chunk, so the two peaks agree.
 *
 * Skipped unless AC2_MEASURE=1. The peak of a process only ever rises, so the two runs are two
 * processes:
 *
 *   AC2_MEASURE=1 AC2_ENTRIES=25000  vendor/bin/codecept run Unit tests/Unit/.../ArtifactParseMemoryTest.php
 *   AC2_MEASURE=1 AC2_ENTRIES=100000 vendor/bin/codecept run Unit tests/Unit/.../ArtifactParseMemoryTest.php
 *
 * @internal
 */
final class ArtifactParseMemoryTest extends Unit
{
    private const int CHUNK = 200;

    public function testThePeakDoesNotFollowTheNumberOfEntries(): void
    {
        if (getenv('AC2_MEASURE') !== '1') {
            $this->markTestSkipped('A measurement, not a regression test: set AC2_MEASURE=1.');
        }

        $entries = (int) getenv('AC2_ENTRIES');
        $path = $this->writeArtifact($entries);
        $spill = $this->createDiscardingSpill();

        $before = memory_get_peak_usage(true);
        $document = (new ArtifactParser($spill))->parse($path);
        $matcher = new ArtifactTargetMatcher(new InMemoryKeyLocalizationResolver());
        $store = $document->getEntryStore();

        for ($offset = 0; $offset < $entries; $offset += self::CHUNK) {
            $rows = [];
            for ($i = $offset; $i < $offset + self::CHUNK && $i < $entries; ++$i) {
                $row = new KeyConfig();
                $row->setId($i + 1);
                $row->setIdentifier('K' . $i);
                $row->setName('key' . $i);
                $rows[] = $row;
            }

            $matcher->matchEntries($store, ArtifactSection::KEYS, $rows);
        }

        fwrite(STDERR, sprintf(
            "\nAC2 entries=%d peak before=%d after=%d bytes\n",
            $entries,
            $before,
            memory_get_peak_usage(true)
        ));
        @unlink($path);
        $this->assertGreaterThan(0, $entries);
    }

    private function writeArtifact(int $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'artifact');
        $handle = fopen($path, 'wb');
        fwrite($handle, '{"store":{"identifier":"S","name":"ETIM"}');

        foreach (ArtifactSection::cases() as $section) {
            if ($section === ArtifactSection::STORE) {
                continue;
            }

            fwrite($handle, ',"' . $section->value . '":[');
            $count = $section === ArtifactSection::KEYS ? $entries : 0;

            for ($i = 0; $i < $count; ++$i) {
                fwrite($handle, ($i > 0 ? ',' : '') . json_encode([
                    'identifier' => 'K' . $i,
                    'name' => 'key' . $i,
                    'type' => 'input',
                    'definition' => ['fieldtype' => 'input', 'title' => 'Key ' . $i],
                    'enabled' => true,
                ]));
            }

            fwrite($handle, ']');
        }

        fwrite($handle, '}');
        fclose($handle);

        return $path;
    }

    private function createDiscardingSpill(): ArtifactEntryStoreInterface
    {
        return new class() implements ArtifactEntryStoreInterface {
            public function open(): ArtifactEntryStoreInterface
            {
                return $this;
            }

            public function add(ArtifactSection $section, string $entryKey, ?string $name, array $entry): bool
            {
                return true;
            }

            public function flush(): bool
            {
                return true;
            }

            public function findByKeys(ArtifactSection $section, array $entryKeys): array
            {
                return [];
            }

            public function findByNames(ArtifactSection $section, array $names): array
            {
                return [];
            }

            public function claim(ArtifactSection $section, array $claims): void
            {
            }

            public function entries(ArtifactSection $section): Generator
            {
                yield from [];
            }

            public function unclaimed(ArtifactSection $section): Generator
            {
                yield from [];
            }

            public function close(): void
            {
            }
        };
    }
}

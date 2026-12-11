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

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyContext;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyLedger;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer\ApplyReport;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function array_chunk;
use function array_filter;
use function array_map;
use function count;
use function in_array;
use function range;
use function str_starts_with;

/**
 * What an apply knows about its entries is behind the spill and not in PHP: the ledger answers the
 * same with or without one, and a chunk that announces what it will ask costs a few statements
 * where asking one by one would cost one per entry.
 *
 * @internal
 */
final class ApplyLedgerTest extends Unit
{
    private const int ENTRIES = 1000;

    /**
     * @var list<string>
     */
    private array $log = [];

    public function testAKeyNotedIsReadBackWhetherOrNotItWasWrittenOut(): void
    {
        $ledger = new ApplyLedger($this->createSpill());

        $ledger->put('a', '1');
        $this->assertSame('1', $ledger->get('a'));

        $ledger->release();
        $this->assertSame(['spill.remember:1'], $this->log);
        $this->assertSame('1', $ledger->get('a'));
        $this->assertNull($ledger->get('never noted'));
    }

    public function testAKeyNotedAgainTakesTheLastValueAcrossAChunk(): void
    {
        $ledger = new ApplyLedger($this->createSpill());

        $ledger->put('a', 'first');
        $ledger->release();
        $ledger->put('a', 'second');
        $ledger->release();

        $this->assertSame('second', $ledger->get('a'));
    }

    public function testWithoutASpillTheLedgerIsTheCacheAndNothingIsLost(): void
    {
        $ledger = new ApplyLedger();

        $ledger->put('a', '1');
        $ledger->release();
        $ledger->warm(['a', 'b']);

        $this->assertSame('1', $ledger->get('a'));
        $this->assertNull($ledger->get('b'));
    }

    /**
     * @dataProvider contextProvider
     */
    public function testTheContextDecidesTheSameWithTheLedgerBehindTheSpillAsInPhp(bool $behindSpill): void
    {
        $context = $this->createContext($behindSpill);

        $context->register(ArtifactSection::GROUPS, 'G1', 11);
        $context->plan(ArtifactSection::KEYS, 'K1');
        $context->skip(ArtifactSection::KEYS, 'K2');
        $this->assertTrue($context->claimName(ArtifactSection::GROUPS, 'Height'));
        $context->startChunk();

        $this->assertSame(11, $context->resolve(ArtifactSection::GROUPS, 'G1'));
        $this->assertNull($context->resolve(ArtifactSection::KEYS, 'G1'));
        $this->assertSame('G1', $context->identifierOf(ArtifactSection::GROUPS, 11));
        $this->assertTrue($context->isKnown(ArtifactSection::GROUPS, 'G1'));
        $this->assertTrue($context->isKnown(ArtifactSection::KEYS, 'K1'));
        $this->assertNull($context->resolve(ArtifactSection::KEYS, 'K1'));
        $this->assertTrue($context->isSkipped(ArtifactSection::KEYS, 'K2'));
        $this->assertFalse($context->isSkipped(ArtifactSection::GROUPS, 'K2'));
        // a name is another entry's once taken, whatever the case, and in no other section
        $this->assertFalse($context->claimName(ArtifactSection::GROUPS, 'height'));
        $this->assertTrue($context->claimName(ArtifactSection::COLLECTIONS, 'height'));
    }

    /**
     * @dataProvider contextProvider
     */
    public function testTwoEntriesThatCarryTheirNameMayShareItButNotWithOneThatWritesIt(bool $behindSpill): void
    {
        $context = $this->createContext($behindSpill);

        $this->assertTrue($context->claimName(ArtifactSection::GROUPS, 'Shared', true));
        $context->startChunk();
        $this->assertTrue($context->claimName(ArtifactSection::GROUPS, 'shared', true));
        $this->assertFalse($context->claimName(ArtifactSection::GROUPS, 'SHARED'));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function contextProvider(): array
    {
        return ['in php' => [false], 'behind the spill' => [true]];
    }

    public function testAChunkThatAnnouncesWhatItAsksCostsAFewStatementsNotOnePerEntry(): void
    {
        $context = $this->createContext(true);
        $identifiers = array_map(static fn (int $i): string => 'G' . $i, range(0, self::ENTRIES - 1));

        foreach ($identifiers as $i => $identifier) {
            $context->register(ArtifactSection::GROUPS, $identifier, $i + 1);
        }

        $context->startChunk();
        $this->log = [];

        foreach (array_chunk($identifiers, 200) as $chunk) {
            $context->startChunk();
            $context->preload(ArtifactSection::GROUPS, $chunk);

            foreach ($chunk as $identifier) {
                $this->assertTrue($context->isKnown(ArtifactSection::GROUPS, $identifier));
                $this->assertNotNull($context->resolve(ArtifactSection::GROUPS, $identifier));
                $this->assertFalse($context->isSkipped(ArtifactSection::GROUPS, $identifier));
            }
        }

        $lookups = count(array_filter($this->log, static fn (string $step): bool => str_starts_with($step, 'spill.recall')));
        $this->assertLessThanOrEqual(5, $lookups);
        $this->assertTrue(in_array('spill.recall:600', $this->log, true));
    }

    private function createContext(bool $behindSpill): ApplyContext
    {
        return new ApplyContext(
            false,
            new ApplyReport(),
            null,
            $behindSpill ? new ApplyLedger($this->createSpill()) : new ApplyLedger()
        );
    }

    private function createSpill(): RecordingArtifactEntryStore
    {
        $this->log = [];

        return new RecordingArtifactEntryStore(new InMemoryArtifactEntryStore(), $this->log);
    }
}

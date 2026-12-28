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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Transfer;

use Closure;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ArtifactSection;
use function mb_strtolower;
use function sprintf;

/**
 * The state one apply carries across its seven steps: the store it writes into, what it has
 * decided so far, and the row ids the identifiers of the earlier sections resolved to - a relation
 * can only be written once both of its endpoints are known by id.
 *
 * What it holds per entry of the file - the ids the identifiers resolved to and the identifiers the
 * ids resolved to (a relation of the target names its endpoints by the identifiers their rows carry,
 * and an adopted row carries the file's only once the adoption is written, which a dry run never does),
 * the identifiers planned (a reference the file itself declares is valid in both modes), the identifiers
 * skipped, and the names already answered for (a file naming two identifiers the same way is refused in
 * both modes) - is in the {@see ApplyLedger}, not in PHP. A chunk of work announces what it will ask
 * with {@see self::startChunk()} and {@see self::preload()}, which only saves statements.
 *
 * @internal
 */
final class ApplyContext
{
    private const string CLAIM_WRITTEN = 'written';

    private const string CLAIM_CARRIED = 'carried';

    private const string RESOLVED = 'resolved';

    private const string IDENTIFIER_OF = 'identifier';

    private const string PLANNED = 'planned';

    private const string SKIPPED = 'skipped';

    private const string NAME = 'name';

    /**
     * The names this run is renaming rows away from, per level: the store still holds them until the
     * rename is written, and a dry run never writes it, so what asks the store has to ask this too.
     *
     * @var array<string, array<string, bool>>
     */
    private array $vacatedNames = [];

    /**
     * @var array<string, bool>
     */
    private array $disabledKeys = [];

    /**
     * The keys the target carries disabled and the file says nothing about, per identifier.
     *
     * Kept apart from the keys the file itself disables, because the two are refused with different
     * words: one is a file contradicting itself, the other a file naming a key the target hides.
     *
     * @var array<string, bool>
     */
    private array $targetDisabledKeys = [];

    private bool $storeCreated = false;

    private bool $targetCleared = false;

    private ?int $storeId = null;

    public function __construct(
        private readonly bool $dryRun,
        private readonly ApplyReport $report,
        private readonly ?Closure $onDecision = null,
        private readonly ApplyLedger $ledger = new ApplyLedger(),
    ) {
    }

    /**
     * Starts a chunk of work: what the last one noted is written out and its answers let go.
     */
    public function startChunk(): void
    {
        $this->ledger->release();
    }

    /**
     * Reads ahead what the chunk is about to ask about a section's entries, in a few statements
     * rather than one per question: by identifier (resolved, planned and skipped), by row id, and by
     * name (the names already answered for).
     *
     * @param list<string> $identifiers
     * @param list<int> $ids
     * @param list<string> $names
     */
    public function preload(ArtifactSection $section, array $identifiers = [], array $ids = [], array $names = []): void
    {
        $keys = [];

        foreach ($identifiers as $identifier) {
            $keys[] = $this->ledgerKey(self::RESOLVED, $section, $identifier);
            $keys[] = $this->ledgerKey(self::PLANNED, $section, $identifier);
            $keys[] = $this->ledgerKey(self::SKIPPED, $section, $identifier);
        }

        foreach ($ids as $id) {
            $keys[] = $this->ledgerKey(self::IDENTIFIER_OF, $section, (string) $id);
        }

        foreach ($names as $name) {
            $keys[] = $this->ledgerKey(self::NAME, $section, mb_strtolower($name));
        }

        $this->ledger->warm($keys);
    }

    private function ledgerKey(string $kind, ArtifactSection $section, string $subject): string
    {
        return $kind . "\0" . $section->value . "\0" . $subject;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function getReport(): ApplyReport
    {
        return $this->report;
    }

    public function getStoreId(): ?int
    {
        return $this->storeId;
    }

    public function setStoreId(?int $storeId): void
    {
        $this->storeId = $storeId;
    }

    /**
     * Whether this apply created the store, in which case no row of it predates the run and nothing
     * is skipped for sharing a name with one.
     */
    public function isStoreCreated(): bool
    {
        return $this->storeCreated;
    }

    public function setStoreCreated(bool $storeCreated): void
    {
        $this->storeCreated = $storeCreated;
    }

    /**
     * Whether this apply took everything the target held out before writing the file into it
     * ({@see StoreMemberPurgerInterface}).
     *
     * A dry run removes nothing, so the rows are still there to be read - and reading them would
     * make the two modes disagree about the one thing the dry run is asked for. What is walked is
     * what is matched ({@see ArtifactTargetMatcherInterface::walkTargetChunksByIdCursor()}), so the flag
     * is what closes the walks instead, and both modes then decide the file against an empty store.
     */
    public function isTargetCleared(): bool
    {
        return $this->targetCleared;
    }

    public function setTargetCleared(bool $targetCleared): void
    {
        $this->targetCleared = $targetCleared;
    }

    /**
     * Whether no row of the store predates this run: it created the store, or it removed everything
     * the store held. Nothing is then skipped for sharing a name with a row that is not there.
     */
    public function holdsNoPriorRows(): bool
    {
        return $this->storeCreated || $this->targetCleared;
    }

    /**
     * Counts the decision and hands it on as one line, so that a command can print the entries as
     * they are decided instead of holding them all.
     */
    public function record(ApplyOutcome $outcome, string $entry): void
    {
        $this->report->record($outcome, $entry);

        if ($this->onDecision !== null) {
            ($this->onDecision)(sprintf('%s: %s', $outcome->value, $entry));
        }
    }

    public function register(ArtifactSection $section, string $identifier, int $id): void
    {
        $this->ledger->put($this->ledgerKey(self::RESOLVED, $section, $identifier), (string) $id);
        $this->ledger->put($this->ledgerKey(self::IDENTIFIER_OF, $section, (string) $id), $identifier);
        $this->plan($section, $identifier);
    }

    public function resolve(ArtifactSection $section, string $identifier): ?int
    {
        $id = $this->ledger->get($this->ledgerKey(self::RESOLVED, $section, $identifier));

        return $id === null ? null : (int) $id;
    }

    /**
     * The identifier this run has resolved for the row, or null for a row it has not registered.
     *
     * A relation reads its endpoints through this rather than off the row it was read with, because
     * an adopted row carries the file's identifier only once the adoption is written.
     */
    public function identifierOf(ArtifactSection $section, int $id): ?string
    {
        return $this->ledger->get($this->ledgerKey(self::IDENTIFIER_OF, $section, (string) $id));
    }

    /**
     * Records that the entry exists as far as the rest of the run is concerned, without an id.
     */
    public function plan(ArtifactSection $section, string $identifier): void
    {
        $this->ledger->put($this->ledgerKey(self::PLANNED, $section, $identifier), '1');
    }

    /**
     * Whether the entry is one this run has seen at all - planned, or resolved to a row.
     */
    public function isKnown(ArtifactSection $section, string $identifier): bool
    {
        return $this->ledger->get($this->ledgerKey(self::PLANNED, $section, $identifier)) !== null;
    }

    public function skip(ArtifactSection $section, string $identifier): void
    {
        $this->ledger->put($this->ledgerKey(self::SKIPPED, $section, $identifier), '1');
    }

    public function isSkipped(ArtifactSection $section, string $identifier): bool
    {
        return $this->ledger->get($this->ledgerKey(self::SKIPPED, $section, $identifier)) !== null;
    }

    /**
     * Takes the name for the entry, or reports that this run has already given it to another one.
     *
     * An entry whose matched row already carries the name ($carried) writes nothing new: any number of
     * those may share it, which is how a store already holding two rows of one name applies its own
     * export. It still conflicts with an entry that writes the name, in either order.
     */
    public function claimName(ArtifactSection $section, string $name, bool $carried = false): bool
    {
        $claim = $this->ledgerKey(self::NAME, $section, mb_strtolower($name));
        $held = $this->ledger->get($claim);

        if ($held !== null) {
            return $carried && $held === self::CLAIM_CARRIED;
        }

        $this->ledger->put($claim, $carried ? self::CLAIM_CARRIED : self::CLAIM_WRITTEN);

        return true;
    }

    public function vacateName(ArtifactSection $section, string $name): void
    {
        $this->vacatedNames[$section->value][mb_strtolower($name)] = true;
    }

    public function isNameVacated(ArtifactSection $section, string $name): bool
    {
        return $this->vacatedNames[$section->value][mb_strtolower($name)] ?? false;
    }

    public function markKeyDisabled(string $identifier): void
    {
        $this->disabledKeys[$identifier] = true;
    }

    public function isKeyDisabled(string $identifier): bool
    {
        return $this->disabledKeys[$identifier] ?? false;
    }

    public function markKeyDisabledInTarget(string $identifier): void
    {
        $this->targetDisabledKeys[$identifier] = true;
    }

    public function isKeyDisabledInTarget(string $identifier): bool
    {
        return $this->targetDisabledKeys[$identifier] ?? false;
    }
}

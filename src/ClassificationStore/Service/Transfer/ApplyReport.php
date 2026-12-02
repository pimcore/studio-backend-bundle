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

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Util\Constant\ApplyOutcome;
use function count;
use function sprintf;

/**
 * What an apply decided, counted in full and named up to a cap.
 *
 * The counts are the part that is always complete; the named lists stop at the cap and say how
 * many they left out, because a store of ETIM shape decides tens of thousands of entries and a
 * report that grew with them would be the one thing in this path that does.
 *
 * @internal
 */
final class ApplyReport
{
    /**
     * How many entries one category names before it says how many it left out. An implementation
     * limit of this report rather than a value anything else reads: a caller asks what the report
     * says, and {@see self::getNamed()} carries the overflow marker that tells a capped list from a
     * complete one.
     */
    private const int NAMED_ENTRY_CAP = 50;

    /**
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * @var array<string, list<string>>
     */
    private array $named = [];

    /**
     * @var list<LabelColumnBinding>
     */
    private array $labelColumns = [];

    /**
     * @var array<string, int>
     */
    private array $labelColumnsTaken = [];

    private bool $groupRemoved = false;

    public function record(ApplyOutcome $outcome, string $entry): void
    {
        $key = $outcome->value;
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;

        if (count($this->named[$key] ?? []) < self::NAMED_ENTRY_CAP) {
            $this->named[$key][] = $entry;
        }
    }

    public function getCount(ApplyOutcome $outcome): int
    {
        return $this->counts[$outcome->value] ?? 0;
    }

    /**
     * @return array<string, int>
     */
    public function getCounts(): array
    {
        $counts = [];
        foreach (ApplyOutcome::cases() as $outcome) {
            $counts[$outcome->value] = $this->getCount($outcome);
        }

        return $counts;
    }

    /**
     * The named entries of one category, with an explicit marker in place of what the cap left
     * out - part of what the report says, not a silent truncation.
     *
     * @return list<string>
     */
    public function getNamed(ApplyOutcome $outcome): array
    {
        $entries = $this->named[$outcome->value] ?? [];
        $left = $this->getCount($outcome) - count($entries);

        if ($left > 0) {
            $entries[] = sprintf('and %d more', $left);
        }

        return $entries;
    }

    /**
     * Keeps the decision about one label column as the record it is, beside the sentence
     * {@see self::getNamed()} carries it as. The cap is taken per state rather than over the list,
     * so a file of mostly bound columns cannot push the ones a person has to act on out of it.
     */
    public function keepLabelColumn(LabelColumnBinding $binding): void
    {
        $key = $binding->getOutcome()->value;
        $taken = $this->labelColumnsTaken[$key] ?? 0;

        if ($taken >= self::NAMED_ENTRY_CAP) {
            return;
        }

        $this->labelColumnsTaken[$key] = $taken + 1;
        $this->labelColumns[] = $binding;
    }

    /**
     * Every label column this apply decided, in the order the file carries them; the counts of the
     * three label outcomes stay the complete ones ({@see self::getCount()}).
     *
     * @return list<LabelColumnBinding>
     */
    public function getLabelColumns(): array
    {
        return $this->labelColumns;
    }

    /**
     * Notes that the apply removes, or on a dry run would remove, a group of the store, which takes
     * every stored value under it with it.
     */
    public function markGroupRemoved(): void
    {
        $this->groupRemoved = true;
    }

    public function hasRemovedGroup(): bool
    {
        return $this->groupRemoved;
    }

    public function hasConflicts(): bool
    {
        return $this->getCount(ApplyOutcome::CONFLICT) > 0;
    }
}

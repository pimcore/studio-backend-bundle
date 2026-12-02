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
use function array_map;
use function implode;
use function sprintf;

/**
 * What one source column of the file was decided to be, and how that reads in the report.
 *
 * @internal
 */
final readonly class LabelColumnBinding
{
    private const string COLUMN = 'label column "%s"';

    private const string NOT_CONFIRMED = 'no system language is confirmed for it, and none is proposed';

    private const string NOT_DECLARED = 'the document carries labels under it but does not name it'
        . ' among its label columns, so nothing was decided for it and its labels are skipped';

    /**
     * @param list<LabelColumnCandidate> $candidates
     */
    private function __construct(
        private string $sourceColumn,
        private ApplyOutcome $outcome,
        private ?string $language,
        private array $candidates,
        private ?string $reason = null,
    ) {
    }

    public static function bound(string $sourceColumn, string $language): self
    {
        return new self($sourceColumn, ApplyOutcome::LABEL_BOUND, $language, []);
    }

    /**
     * @param list<LabelColumnCandidate> $candidates
     */
    public static function ambiguous(string $sourceColumn, array $candidates): self
    {
        return new self($sourceColumn, ApplyOutcome::LABEL_AMBIGUOUS, null, $candidates);
    }

    public static function unmapped(string $sourceColumn): self
    {
        return new self($sourceColumn, ApplyOutcome::LABEL_UNMAPPED, null, [], self::NOT_CONFIRMED);
    }

    /**
     * A column the entries carry that the document never declared: unmapped like any other column
     * nothing writes labels under, and named as the structural miss it is rather than as a name no
     * language could be read from.
     */
    public static function undiscovered(string $sourceColumn): self
    {
        return new self($sourceColumn, ApplyOutcome::LABEL_UNMAPPED, null, [], self::NOT_DECLARED);
    }

    public function getSourceColumn(): string
    {
        return $this->sourceColumn;
    }

    public function getOutcome(): ApplyOutcome
    {
        return $this->outcome;
    }

    /**
     * The language this column's labels are written in, and null for every column nothing confirms.
     */
    public function getLanguage(): ?string
    {
        return $this->language;
    }

    /**
     * @return list<LabelColumnCandidate>
     */
    public function getCandidates(): array
    {
        return $this->candidates;
    }

    public function describe(): string
    {
        $column = sprintf(self::COLUMN, $this->sourceColumn);

        if ($this->outcome === ApplyOutcome::LABEL_BOUND) {
            return sprintf('%s -> language "%s"', $column, (string) $this->language);
        }

        if ($this->reason !== null) {
            return sprintf('%s: %s', $column, $this->reason);
        }

        return sprintf(
            '%s: proposes %s; none is confirmed, so the column is skipped',
            $column,
            implode(', ', array_map(
                static fn (LabelColumnCandidate $candidate): string => $candidate->describe(),
                $this->candidates
            ))
        );
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service;

use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;

/**
 * The three strings a key layout shows a key under - its title, its description, and the tooltip
 * composed from the two - resolved in one walk so that a value and the provenance published beside
 * it cannot drift apart.
 *
 * The tooltip is a composed string rather than a {@see ResolvedLabel}: it is assembled here, so no
 * single rung answers for it, and "already written in the requested language" holds for it only
 * when every half that went into it came from a stored label row AND the composed string is the one
 * the layout definition actually carries - a definition that brings its own tooltip keeps it, and
 * that one is a technical string the shared translations still answer for.
 *
 * @internal
 */
final readonly class KeyLabels
{
    public function __construct(
        private ResolvedLabel $title,
        private ResolvedLabel $description,
        private ?string $tooltip,
        private bool $tooltipTranslated,
    ) {
    }

    public function getTitle(): ResolvedLabel
    {
        return $this->title;
    }

    public function getDescription(): ResolvedLabel
    {
        return $this->description;
    }

    public function getTooltip(): ?string
    {
        return $this->tooltip;
    }

    public function isTooltipTranslated(): bool
    {
        return $this->tooltipTranslated;
    }
}

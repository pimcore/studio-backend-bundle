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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service;

use Pimcore\Model\DataObject\Classificationstore\OptionLabelResolverInterface;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;

/**
 * A recording stand-in for core's option label resolver. The language chain is core's to prove
 * (OptionLabelResolverTest), so this one looks the requested language up exactly; what it records
 * is the address every lookup was made under, which is what the bundle decides.
 *
 * @internal
 */
final class InMemoryOptionLabelResolver implements OptionLabelResolverInterface
{
    /**
     * @var list<array{keyId: int, optionValue: string, language: string}>
     */
    public array $calls = [];

    /**
     * @param array<int, array<string, array<string, string>>> $labels key id => language =>
     *        option value => stored label
     */
    public function __construct(private readonly array $labels = [])
    {
    }

    public function preload(array $keyIds, string $language): void
    {
    }

    public function getLabel(int $keyId, string $optionValue, string $language): ?string
    {
        return $this->resolveLabel($keyId, $optionValue, $language)->getValue();
    }

    public function resolveLabel(int $keyId, string $optionValue, string $language): ResolvedLabel
    {
        $this->calls[] = ['keyId' => $keyId, 'optionValue' => $optionValue, 'language' => $language];

        $stored = $this->labels[$keyId][$language][$optionValue] ?? null;

        return $stored === null ? ResolvedLabel::none() : ResolvedLabel::fromLabelRow($stored);
    }
}

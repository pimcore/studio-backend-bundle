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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\OptionLabel;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelStorageInterface;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use function ksort;

/**
 * The option-label table as the storage contract describes it: rows keyed by (keyId, optionValue,
 * language), read back ordered by option value and then by language, and a write carrying no label
 * leaving no row - which is the rule {@see OptionLabelStorageInterface::write()} states.
 *
 * @internal
 */
final class InMemoryOptionLabelStorage implements OptionLabelStorageInterface
{
    /**
     * @var array<int, array<string, array<string, string>>>
     */
    private array $rows = [];

    /**
     * @var list<array{method: string, address: string, label: ?string}>
     */
    private array $calls = [];

    /**
     * {@inheritdoc}
     */
    public function getByKey(int $keyId): array
    {
        $stored = $this->rows[$keyId] ?? [];
        ksort($stored);

        $optionLabels = [];

        foreach ($stored as $optionValue => $languages) {
            ksort($languages);

            foreach ($languages as $language => $label) {
                $optionLabel = new OptionLabel();
                $optionLabel->setKeyId($keyId);
                $optionLabel->setOptionValue((string)$optionValue);
                $optionLabel->setLanguage((string)$language);
                $optionLabel->setLabel($label);

                $optionLabels[] = $optionLabel;
            }
        }

        return $optionLabels;
    }

    /**
     * {@inheritdoc}
     */
    public function write(int $keyId, string $optionValue, string $language, ?string $label): void
    {
        $this->record('write', $keyId, $optionValue, $language, $label);

        if ($label === null) {
            unset($this->rows[$keyId][$optionValue][$language]);

            return;
        }

        $this->rows[$keyId][$optionValue][$language] = $label;
    }

    /**
     * {@inheritdoc}
     */
    public function remove(int $keyId, string $optionValue, string $language): void
    {
        $this->record('remove', $keyId, $optionValue, $language, null);

        unset($this->rows[$keyId][$optionValue][$language]);
    }

    public function seed(int $keyId, string $optionValue, string $language, string $label): void
    {
        $this->rows[$keyId][$optionValue][$language] = $label;
    }

    /**
     * @return list<array{method: string, address: string, label: ?string}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    private function record(string $method, int $keyId, string $optionValue, string $language, ?string $label): void
    {
        $this->calls[] = [
            'method' => $method,
            'address' => $keyId . '/' . $optionValue . '/' . $language,
            'label' => $label,
        ];
    }
}

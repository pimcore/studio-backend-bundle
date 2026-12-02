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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelStorageInterface;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use function ksort;

/**
 * The label table as the storage contract describes it: rows keyed by (entityType, entityId,
 * language), read back ordered by language, and a write carrying no text leaving no row - which is
 * the rule {@see LabelStorageInterface::write()} states and {@see Label::isEmpty()} decides.
 *
 * @internal
 */
final class InMemoryLabelStorage implements LabelStorageInterface
{
    /**
     * @var array<string, array<string, array{title: ?string, description: ?string}>>
     */
    private array $rows = [];

    /**
     * @var list<array{method: string, key: string, title: ?string, description: ?string}>
     */
    private array $calls = [];

    /**
     * {@inheritdoc}
     */
    public function getByEntity(LabelEntityType $entityType, int $entityId): array
    {
        $stored = $this->rows[self::entityKey($entityType, $entityId)] ?? [];
        ksort($stored);

        $labels = [];
        foreach ($stored as $language => $texts) {
            $label = new Label();
            $label->setEntityType($entityType);
            $label->setEntityId($entityId);
            $label->setLanguage($language);
            $label->setTitle($texts['title']);
            $label->setDescription($texts['description']);

            $labels[] = $label;
        }

        return $labels;
    }

    /**
     * {@inheritdoc}
     */
    public function write(
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description,
    ): void {
        $this->record('write', $entityType, $entityId, $language, $title, $description);

        if ($title === null && $description === null) {
            unset($this->rows[self::entityKey($entityType, $entityId)][$language]);

            return;
        }

        $this->rows[self::entityKey($entityType, $entityId)][$language] = [
            'title' => $title,
            'description' => $description,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function remove(LabelEntityType $entityType, int $entityId, string $language): void
    {
        $this->record('remove', $entityType, $entityId, $language, null, null);

        unset($this->rows[self::entityKey($entityType, $entityId)][$language]);
    }

    public function seed(
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description
    ): void {
        $this->rows[self::entityKey($entityType, $entityId)][$language] = [
            'title' => $title,
            'description' => $description,
        ];
    }

    /**
     * @return list<array{method: string, key: string, title: ?string, description: ?string}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    private function record(
        string $method,
        LabelEntityType $entityType,
        int $entityId,
        string $language,
        ?string $title,
        ?string $description
    ): void {
        $this->calls[] = [
            'method' => $method,
            'key' => self::entityKey($entityType, $entityId) . '/' . $language,
            'title' => $title,
            'description' => $description,
        ];
    }

    private static function entityKey(LabelEntityType $entityType, int $entityId): string
    {
        return $entityType->value . '/' . $entityId;
    }
}

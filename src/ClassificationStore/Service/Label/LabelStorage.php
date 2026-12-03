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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\Label\Listing;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\Exception\InvalidConfigException;

/**
 * @internal
 */
final readonly class LabelStorage implements LabelStorageInterface
{
    private const string ENTITY_TYPE_CONDITION = '`entityType` = :entityType';

    private const string ENTITY_ID_CONDITION = '`entityId` = :entityId';

    private const string LANGUAGE_COLUMN = 'language';

    /**
     * {@inheritdoc}
     */
    public function getByEntity(LabelEntityType $entityType, int $entityId): array
    {
        $listing = new Listing();
        $listing->addConditionParam(self::ENTITY_TYPE_CONDITION, ['entityType' => $entityType->value]);
        $listing->addConditionParam(self::ENTITY_ID_CONDITION, ['entityId' => $entityId]);
        $listing->setOrderKey(self::LANGUAGE_COLUMN);
        $listing->setOrder('ASC');

        try {
            return $listing->load();
        } catch (Exception $exception) {
            throw new DatabaseException($exception->getMessage(), $exception);
        }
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
        $label = $this->model($entityType, $entityId, $language);
        $label->setTitle($title);
        $label->setDescription($description);

        $this->guarded($label, static function (Label $row): void {
            if ($row->isEmpty()) {
                $row->delete();

                return;
            }

            $row->save();
        });
    }

    /**
     * @throws InvalidArgumentException
     */
    private function model(LabelEntityType $entityType, int $entityId, string $language): Label
    {
        $label = new Label();
        $label->setEntityType($entityType);
        $label->setEntityId($entityId);

        try {
            // the locale itself is stored verbatim; only one too long for the column is refused,
            // because strict SQL mode is off and a truncated one would never be found again
            $label->setLanguage($language);
        } catch (InvalidConfigException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }

        return $label;
    }

    /**
     * @param callable(Label): void $write
     *
     * @throws ElementSavingFailedException
     */
    private function guarded(Label $label, callable $write): void
    {
        try {
            $write($label);
        } catch (Exception $exception) {
            throw new ElementSavingFailedException($label->getEntityId(), $exception->getMessage(), $exception);
        }
    }
}

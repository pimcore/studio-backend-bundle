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

namespace Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel\Listing;
use Pimcore\Model\Exception\InvalidConfigException;

/**
 * @internal
 */
final readonly class OptionLabelStorage implements OptionLabelStorageInterface
{
    private const string KEY_ID_CONDITION = '`keyId` = :keyId';

    private const string KEY_ID_PARAMETER = 'keyId';

    /**
     * {@inheritdoc}
     */
    public function getByKey(int $keyId): array
    {
        $listing = new Listing();
        $listing->addConditionParam(self::KEY_ID_CONDITION, [self::KEY_ID_PARAMETER => $keyId]);
        // the dialog lists an option once with a row per language under it
        $listing->setOrderKey(['optionValue', 'language']);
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
    public function write(int $keyId, string $optionValue, string $language, ?string $label): void
    {
        $optionLabel = $this->model($keyId, $optionValue, $language);
        $optionLabel->setLabel($label);

        // the row is the translation, so a label that is not there is a row that is not there
        $this->guarded($optionLabel, static function (OptionLabel $row): void {
            if ($row->getLabel() === null) {
                $row->delete();

                return;
            }

            $row->save();
        });
    }

    /**
     * {@inheritdoc}
     */
    public function remove(int $keyId, string $optionValue, string $language): void
    {
        $this->guarded($this->model($keyId, $optionValue, $language), static function (OptionLabel $row): void {
            $row->delete();
        });
    }

    /**
     * @throws InvalidArgumentException
     */
    private function model(int $keyId, string $optionValue, string $language): OptionLabel
    {
        $optionLabel = new OptionLabel();
        $optionLabel->setKeyId($keyId);

        try {
            // both are stored verbatim; only one too long for its column is refused, because strict
            // SQL mode is off and a truncated one would never be found again
            $optionLabel->setOptionValue($optionValue);
            $optionLabel->setLanguage($language);
        } catch (InvalidConfigException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), $exception);
        }

        return $optionLabel;
    }

    /**
     * @param callable(OptionLabel): void $write
     *
     * @throws ElementSavingFailedException
     */
    private function guarded(OptionLabel $optionLabel, callable $write): void
    {
        try {
            $write($optionLabel);
        } catch (Exception $exception) {
            throw new ElementSavingFailedException(
                $optionLabel->getKeyId(),
                $exception->getMessage(),
                $exception
            );
        }
    }
}

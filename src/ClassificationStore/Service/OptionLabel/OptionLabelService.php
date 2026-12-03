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

use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\KeyOptionLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\OptionLabel\OptionLabelWrite;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use function in_array;
use function sprintf;

/**
 * @internal
 */
final readonly class OptionLabelService implements OptionLabelServiceInterface
{
    public function __construct(
        private KeyRepositoryInterface $keyRepository,
        private AuthoredOptionsResolverInterface $authoredOptionsResolver,
        private OptionLabelStorageInterface $optionLabelStorage,
        private Connection $connection,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getOptionLabels(int $keyId): KeyOptionLabels
    {
        return $this->currentOptionLabels($this->keyRepository->getById($keyId), $keyId);
    }

    /**
     * {@inheritdoc}
     */
    public function updateOptionLabels(int $keyId, OptionLabelsUpdate $parameters): KeyOptionLabels
    {
        $keyConfig = $this->keyRepository->getById($keyId);

        if (!$this->authoredOptionsResolver->authorsOwnOptions($keyConfig)) {
            throw new InvalidArgumentException(sprintf(
                'Key %d does not author its own options, so its option labels are not editable here.',
                $keyId
            ));
        }

        $entries = $parameters->getOptionLabels();

        $this->refuseUndeclaredValues($keyConfig, $keyId, $entries);

        // one unit of work, so a refused entry leaves the entries before it unapplied
        $this->connection->transactional(function () use ($keyId, $entries): void {
            foreach ($entries as $entry) {
                // an entry carrying no label is handed on as it stands; the storage is the one
                // place that decides a row with nothing in it is no row
                $this->optionLabelStorage->write(
                    $keyId,
                    $entry->getOptionValue(),
                    $entry->getLanguage(),
                    $entry->getLabel()
                );
            }
        });

        return $this->currentOptionLabels($keyConfig, $keyId);
    }

    /**
     * A label is addressed by the option value it belongs to, so a value the key does not declare
     * addresses nothing: the row would be read back and exported as an option that cannot be
     * chosen, and only a later definition write would clear it again. Checked for the whole body
     * before any of it is written, so the refusal leaves nothing behind.
     *
     * @param OptionLabelWrite[] $entries
     *
     * @throws InvalidArgumentException
     */
    private function refuseUndeclaredValues(KeyConfig $keyConfig, int $keyId, array $entries): void
    {
        $declared = $this->authoredOptionsResolver->declaredValues($keyConfig);

        if ($declared === null) {
            throw new InvalidArgumentException(sprintf(
                'Key %d reports no option list to check its option labels against.',
                $keyId
            ));
        }

        foreach ($entries as $entry) {
            if (!in_array($entry->getOptionValue(), $declared, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Key %d does not declare the option "%s".',
                    $keyId,
                    $entry->getOptionValue()
                ));
            }
        }
    }

    private function currentOptionLabels(KeyConfig $keyConfig, int $keyId): KeyOptionLabels
    {
        $details = [];

        foreach ($this->optionLabelStorage->getByKey($keyId) as $optionLabel) {
            $details[] = self::detail($optionLabel);
        }

        return new KeyOptionLabels(
            $keyId,
            $this->authoredOptionsResolver->authorsOwnOptions($keyConfig),
            $details
        );
    }

    private static function detail(OptionLabel $optionLabel): OptionLabelDetail
    {
        return new OptionLabelDetail(
            $optionLabel->getOptionValue(),
            $optionLabel->getLanguage(),
            $optionLabel->getLabel()
        );
    }
}

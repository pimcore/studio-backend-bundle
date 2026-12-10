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

namespace Pimcore\Bundle\StudioBackendBundle\Perspective\Repository;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\DependencyInjection\Configuration;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Perspective\Util\Constant\Perspectives;
use Pimcore\Bundle\StudioBackendBundle\Util\Config\ConfigKeyMapperInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Config\LocationAwareConfigRepository;
use function array_diff;
use function sprintf;

/**
 * @internal
 */
final class PerspectiveConfigRepository implements PerspectiveConfigRepositoryInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private readonly ConfigKeyMapperInterface $configKeyMapper,
        private readonly array $perspectiveConfigurations,
        private readonly array $storageConfig,
        private readonly array $defaultPerspective
    ) {
    }

    private ?LocationAwareConfigRepository $repository = null;

    /**
     * @throws NotFoundException|NotWriteableException
     */
    public function getConfiguration(string $perspectiveId): array
    {
        if ($perspectiveId === Perspectives::DEFAULT_ID->value) {
            return $this->defaultPerspective[Perspectives::DEFAULT_ID->value];
        }

        [$configData, $dataSource] = $this->loadConfig($perspectiveId);
        $configData = $this->configKeyMapper->mapKeysForApp($configData);
        $configData['isWriteable'] = $this->isRepositoryWritable($perspectiveId, $dataSource);
        $configData['id'] = $perspectiveId;

        return $configData;
    }

    /**
     * @throws NotWriteableException
     */
    public function saveConfiguration(string $perspectiveId, array $perspectiveData): void
    {
        $this->assertWriteable($perspectiveId);

        try {
            $snakeCaseData = $this->configKeyMapper->mapKeysForConfig($perspectiveData);
            $this->getRepository()->saveConfig(
                $perspectiveId,
                $snakeCaseData,
                function ($key, $data) {
                    return [
                        Configuration::ROOT_NODE => [
                            Configuration::PERSPECTIVES_NODE => [
                                $key => $data,
                            ],
                        ],
                    ];
                }
            );
        } catch (Exception $exception) {
            throw new ElementSavingFailedException(
                null, $exception->getMessage(),
                previous: $this->databaseCause($exception)
            );
        }
    }

    /**
     * @throws NotFoundException|NotWriteableException
     */
    public function listConfigurations(): array
    {
        $configurations = [];
        // an entry stored under the built-in ID would show up as a second default perspective
        foreach (array_diff($this->getConfigurationKeys(), [Perspectives::DEFAULT_ID->value]) as $key) {
            $configurations[] = $this->getConfiguration($key);
        }

        return $configurations;
    }

    /**
     * @throws NotFoundException|NotWriteableException
     */
    public function deleteConfiguration(
        string $perspectiveId
    ): void {
        $this->assertWriteable($perspectiveId);
        [, $dataSource] = $this->loadConfig($perspectiveId);

        try {
            $this->getRepository()->deleteData($perspectiveId, $dataSource);
        } catch (Exception $exception) {
            throw new NotWriteableException(
                'perspective',
                sprintf(
                    'Perspective configuration (%s) could not be deleted: %s',
                    $perspectiveId,
                    $exception->getMessage()
                ),
                $exception
            );
        }
    }

    /**
     * Only the keys the configured read target can actually load: getConfiguration() reads through
     * the read target, so listing a key that lives in the other location makes it fail with a not
     * found error and takes the whole listing down with it. Without a read target both locations
     * are read, so both sets of keys belong in the listing.
     *
     * @throws Exception
     */
    private function getConfigurationKeys(): array
    {
        $repository = $this->getRepository();

        return $repository->getReadTargets() === []
            ? $repository->fetchAllKeys()
            : $repository->fetchAllKeysByReadTargets();
    }

    private function getRepository(): LocationAwareConfigRepository
    {
        if (!$this->repository) {
            $this->repository = new LocationAwareConfigRepository(
                $this->perspectiveConfigurations,
                Configuration::PERSPECTIVES_NODE,
                $this->storageConfig
            );
        }

        return $this->repository;
    }

    /**
     * @throws NotFoundException
     */
    private function loadConfig(string $perspectiveId): array
    {
        $data = $this->getRepository()->loadConfigByKey($perspectiveId);
        if ($data[0] === null) {
            throw new NotFoundException('Perspective', $perspectiveId);
        }

        return $data;
    }

    /**
     * The built-in perspective and a configuration the write target cannot change are read-only. A new
     * ID has no data source yet, so only the write target decides.
     *
     * @throws NotWriteableException
     */
    private function assertWriteable(string $perspectiveId): void
    {
        $isWriteable = $perspectiveId !== Perspectives::DEFAULT_ID->value && $this->isRepositoryWritable(
            $perspectiveId,
            $this->getRepository()->loadConfigByKey($perspectiveId)[1],
            'Could not write the perspective configuration: %s'
        );

        if (!$isWriteable) {
            throw new NotWriteableException(
                'perspective',
                sprintf('Perspective configuration (%s) is not writeable.', $perspectiveId)
            );
        }
    }

    /**
     * @throws NotWriteableException
     */
    private function isRepositoryWritable(
        ?string $perspectiveId = null,
        ?string $dataSource = null,
        string $message = 'Could not export the perspective configuration: %s'
    ): bool {
        try {
            return $this->getRepository()->isWriteable($perspectiveId, $dataSource);
        } catch (Exception $exception) {
            $message = sprintf($message, $exception->getMessage());

            throw new NotWriteableException('perspective', $message, $exception);
        }
    }
}

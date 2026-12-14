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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Publisher;

use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\DataObject;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;

/**
 * @internal
 */
final readonly class DataObjectVersionPublisher implements DataObjectVersionPublisherInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private DataObjectResolverInterface $dataObjectResolver
    ) {
    }

    /**
     * @throws NotFoundException
     */
    public function publish(
        DataObject $versionDataObject,
        UserInterface $user,
        ?Version $existingVersion = null
    ): void {
        if (!$versionDataObject instanceof DataObject\Concrete) {
            return;
        }

        $currentDataObject = null;
        $dataObjectId = $versionDataObject->getId();
        if ($dataObjectId !== null) {
            $currentDataObject = $this->dataObjectResolver->getById($dataObjectId);
            if ($currentDataObject === null) {
                throw new NotFoundException('Version', $dataObjectId);
            }
        }

        try {
            if ($currentDataObject !== null) {
                // keep the object where it is now, the version snapshot holds the parent it had when it was saved
                $versionDataObject->setParentId($currentDataObject->getParentId());
                $currentKey = $currentDataObject->getKey();
                if ($currentKey !== null) {
                    $versionDataObject->setKey($currentKey);
                }
                $versionDataObject->setPath($currentDataObject->getRealPath());
            }
            $versionDataObject->setPublished(true);
            $versionDataObject->setUserModification($user->getId());
            // the published state is written into the existing version, so the history shows which version went live
            $versionDataObject->save($existingVersion !== null ? ['existingVersion' => $existingVersion] : []);
        } catch (Exception $e) {
            throw new ElementPublishingFailedException(
                $versionDataObject->getId(),
                $e->getMessage(),
                previous: $this->databaseCause($e)
            );
        }
    }
}

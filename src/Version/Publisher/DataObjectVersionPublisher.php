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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\DataObject;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;

/**
 * @internal
 */
final class DataObjectVersionPublisher implements DataObjectVersionPublisherInterface
{
    use DatabaseErrorTrait;

    public function publish(
        DataObject $versionDataObject,
        UserInterface $user,
        ?Version $existingVersion = null
    ): void {
        try {
            if (!$versionDataObject instanceof DataObject\Concrete) {
                return;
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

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
use Pimcore\Model\Asset;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;

/**
 * @internal
 */
final class AssetVersionPublisher implements AssetVersionPublisherInterface
{
    use DatabaseErrorTrait;

    public function publish(
        Asset $versionAsset,
        UserInterface $user,
        ?Version $existingVersion = null
    ): void {
        try {
            $versionAsset->setUserModification($user->getId());
            // the published state is written into the existing version, so the history shows which version went live
            $versionAsset->save($existingVersion !== null ? ['existingVersion' => $existingVersion] : []);
        } catch (Exception $e) {
            throw new ElementPublishingFailedException(
                $versionAsset->getId(),
                $e->getMessage(),
                previous: $this->databaseCause($e)
            );
        }
    }
}

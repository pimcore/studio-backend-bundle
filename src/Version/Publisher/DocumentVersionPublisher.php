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
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Model\Document;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;

/**
 * @internal
 */
final readonly class DocumentVersionPublisher implements DocumentVersionPublisherInterface
{
    use DatabaseErrorTrait;

    public function __construct(
        private DocumentResolverInterface $documentResolver
    ) {
    }

    /**
     * @throw NotFoundException
     */
    public function publish(
        Document $versionDocument,
        UserInterface $user,
        ?Version $existingVersion = null
    ): void {
        $currentDocument = $this->documentResolver->getById($versionDocument->getId());
        if (!$currentDocument) {
            throw new NotFoundException('Version', $versionDocument->getId());
        }

        try {
            $versionDocument->setPublished(true);
            // keep the document where it is now, the version snapshot holds the parent it had when it was saved
            $versionDocument->setParentId($currentDocument->getParentId());
            $versionDocument->setKey($currentDocument->getKey());
            $versionDocument->setPath($currentDocument->getRealPath() ?? $currentDocument->getPath());
            $versionDocument->setUserModification($user->getId());
            // the published state is written into the existing version, so the history shows which version went live
            $versionDocument->save($existingVersion !== null ? ['existingVersion' => $existingVersion] : []);
        } catch (Exception $e) {
            throw new ElementPublishingFailedException(
                $versionDocument->getId(),
                $e->getMessage(),
                previous: $this->databaseCause($e)
            );
        }
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Patcher\Adapter;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Adapter\PublishAdapter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\Snippet;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class PublishAdapterTest extends Unit
{
    /**
     * @throws Exception
     */
    public function testUnpublishesADocumentOfEveryType(): void
    {
        foreach ([Page::class, Snippet::class, Email::class, Link::class, Hardlink::class, Folder::class] as $type) {
            $document = $this->createMock($type);
            // a call to a method documents do not have ends up in the magic method of the model
            $document->expects($this->never())->method('__call');
            $document->expects($this->once())->method('setPublished')->with(false);

            $this->unpublishAdapter()->patch($document, ['published' => false], $this->makeEmpty(UserInterface::class));
        }
    }

    /**
     * @throws Exception
     */
    public function testUnpublishesADataObjectWithoutMandatoryCheck(): void
    {
        $object = $this->createMock(Concrete::class);
        $object->expects($this->once())->method('setOmitMandatoryCheck')->with(true);
        $object->expects($this->once())->method('setPublished')->with(false);

        $this->unpublishAdapter()->patch($object, ['published' => false], $this->makeEmpty(UserInterface::class));
    }

    /**
     * @throws Exception
     */
    private function unpublishAdapter(): PublishAdapter
    {
        $securityService = $this->createMock(SecurityServiceInterface::class);
        $securityService->expects($this->once())
            ->method('hasElementPermission')
            ->with($this->anything(), $this->anything(), ElementPermissions::UNPUBLISH_PERMISSION);

        return new PublishAdapter($securityService);
    }
}

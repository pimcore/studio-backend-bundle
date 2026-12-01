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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DataService;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentTypeServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Workflow\Service\WorkflowDetailsServiceInterface;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Link;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class DataServiceTest extends Unit
{
    public function testSettingsDataCannotSetIdentityPlacementOrLock(): void
    {
        $adapter = new class() implements SetterDataInterface {
            public array $received = [];

            public function setData(Document $document, array $data, UserInterface $user): void
            {
                $this->received = $data;
            }
        };
        $service = new DataService(
            $this->makeEmpty(DocumentTypeServiceInterface::class, ['tryTypeAdapter' => $adapter]),
            $this->makeEmpty(WorkflowDetailsServiceInterface::class),
        );

        $service->updateDocumentData(
            $this->makeEmpty(Link::class, ['getType' => 'link']),
            [
                'key' => 'kept-top-level',
                'settingsData' => [
                    'key' => 'a',
                    'KEY' => 'b',
                    'parentId' => 5,
                    'parentid' => 6,
                    'id' => 7,
                    'Id' => 8,
                    'values' => ['id' => 9],
                    'locked' => null,
                    'Locked' => 'propagate',
                    'index' => 0,
                    'INDEX' => 1,
                    'title' => 'kept',
                ],
            ],
            $this->makeEmpty(UserInterface::class)
        );

        $this->assertSame(
            ['key' => 'kept-top-level', 'settingsData' => ['title' => 'kept']],
            $adapter->received
        );
    }
}

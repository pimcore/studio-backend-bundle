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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Version\Publisher;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Version\Publisher\DataObjectVersionPublisher;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use ReflectionClass;

/**
 * @internal
 */
final class DataObjectVersionPublisherTest extends Unit
{
    private const int USER_ID = 7;

    /**
     * Publishing a version must write the published state into that version (`existingVersion` save parameter)
     * instead of letting save() create a new one, so the history shows which version went live.
     */
    public function testPublishWritesThePublishedStateIntoTheVersion(): void
    {
        $version = $this->createVersion();

        $dataObject = $this->createMock(Concrete::class);
        $dataObject->expects($this->once())->method('setPublished')->with(true);
        $dataObject->expects($this->once())->method('setUserModification')->with(self::USER_ID);
        $dataObject->expects($this->once())->method('save')->with(['existingVersion' => $version]);

        ($this->createPublisher($this->createMock(Concrete::class)))->publish($dataObject, $this->createUser(), $version);
    }

    /**
     * Without an existing version (e.g. an older or an auto-save version, see VersionService) the published state
     * is saved as a new version
     */
    public function testPublishWithoutAnExistingVersionSavesANewVersion(): void
    {
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->expects($this->once())->method('save')->with([]);

        ($this->createPublisher($this->createMock(Concrete::class)))->publish($dataObject, $this->createUser());
    }

    public function testPublishIgnoresElementsWithoutVersions(): void
    {
        $folder = $this->createMock(Folder::class);
        $folder->expects($this->never())->method('save');

        ($this->createPublisher($this->createMock(Concrete::class)))->publish($folder, $this->createUser(), $this->createVersion());
    }

    public function testFailedSaveIsReportedAsPublishingFailure(): void
    {
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getId')->willReturn(5);
        $dataObject->method('save')->willThrowException(new Exception('save failed'));

        $this->expectException(ElementPublishingFailedException::class);
        ($this->createPublisher($this->createMock(Concrete::class)))->publish($dataObject, $this->createUser(), $this->createVersion());
    }

    public function testPublishKeepsTheCurrentLocation(): void
    {
        $current = $this->createMock(Concrete::class);
        $current->method('getParentId')->willReturn(5);
        $current->method('getKey')->willReturn('spec');
        $current->method('getRealPath')->willReturn('/objects/');

        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getId')->willReturn(9);
        $dataObject->expects($this->once())->method('setParentId')->with(5);
        $dataObject->expects($this->once())->method('setKey')->with('spec');
        $dataObject->expects($this->once())->method('setPath')->with('/objects/');
        $dataObject->expects($this->once())->method('save');

        $this->createPublisher($current)->publish($dataObject, $this->createUser());
    }

    public function testPublishFailsWhenTheObjectNoLongerExists(): void
    {
        $dataObject = $this->createMock(Concrete::class);
        $dataObject->method('getId')->willReturn(9);
        $dataObject->expects($this->never())->method('save');

        $this->expectException(NotFoundException::class);
        $this->createPublisher(null)->publish($dataObject, $this->createUser());
    }

    private function createPublisher(?Concrete $current): DataObjectVersionPublisher
    {
        $resolver = $this->createMock(DataObjectResolverInterface::class);
        $resolver->method('getById')->willReturn($current);

        return new DataObjectVersionPublisher($resolver);
    }

    private function createUser(): UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getId')->willReturn(self::USER_ID);

        return $user;
    }

    private function createVersion(): Version
    {
        // Version's constructor pulls its services from the container
        return (new ReflectionClass(Version::class))->newInstanceWithoutConstructor();
    }
}

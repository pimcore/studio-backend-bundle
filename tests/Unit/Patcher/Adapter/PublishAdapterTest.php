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

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Patcher\Adapter\PublishAdapter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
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
    private const string KEY = 'published';

    /**
     * @dataProvider unchangedStateProvider
     */
    public function testMissingOrNullValueLeavesThePublishedStateAlone(string $class, array $data): void
    {
        $element = $this->createElement($class, Expected::never());

        $this->createAdapter(Expected::never())->patch($element, $data, $this->makeEmpty(UserInterface::class));
    }

    public static function unchangedStateProvider(): array
    {
        return [
            'object, missing' => [Concrete::class, []],
            'object, null' => [Concrete::class, [self::KEY => null]],
            'document, missing' => [Document::class, []],
            'document, null' => [Document::class, [self::KEY => null]],
        ];
    }

    /**
     * @dataProvider booleanProvider
     */
    public function testBooleanValueSetsThePublishedState(string $class, bool $published, string $permission): void
    {
        $element = $this->createElement($class, Expected::once(
            function (bool $value) use ($published, $class) {
                $this->assertSame($published, $value);

                return $this->makeEmpty($class);
            }
        ));
        // The third argument of hasElementPermission() is the permission.
        $permissionCheck = Expected::once(
            function (mixed ...$arguments) use ($permission): void {
                $this->assertSame($permission, $arguments[2]);
            }
        );

        $this->createAdapter($permissionCheck)
            ->patch($element, [self::KEY => $published], $this->makeEmpty(UserInterface::class));
    }

    public static function booleanProvider(): array
    {
        return [
            'object, true' => [Concrete::class, true, ElementPermissions::PUBLISH_PERMISSION],
            'object, false' => [Concrete::class, false, ElementPermissions::UNPUBLISH_PERMISSION],
            'document, true' => [Document::class, true, ElementPermissions::PUBLISH_PERMISSION],
            'document, false' => [Document::class, false, ElementPermissions::UNPUBLISH_PERMISSION],
        ];
    }

    public function testOtherValuesAreStillRejected(): void
    {
        $element = $this->createElement(Concrete::class, Expected::never());

        $this->expectException(ElementSavingFailedException::class);

        $this->createAdapter(Expected::never())
            ->patch($element, [self::KEY => 'yes'], $this->makeEmpty(UserInterface::class));
    }

    private function createElement(string $class, mixed $setPublished): Concrete|Document
    {
        return $this->makeEmpty($class, ['setPublished' => $setPublished]);
    }

    private function createAdapter(mixed $permissionCheck): PublishAdapter
    {
        return new PublishAdapter(
            $this->makeEmpty(SecurityServiceInterface::class, ['hasElementPermission' => $permissionCheck])
        );
    }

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

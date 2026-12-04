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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Element\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Hydrator\ElementUsageHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementUsageService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

/**
 * @internal
 */
final class ElementUsageServiceTest extends Unit
{
    /**
     * Assets have no "save" workspace permission, so checking it always denied
     * non-admin users and the usage was silently skipped.
     *
     * @throws Exception
     */
    public function testReplaceElementUsageChecksPublishPermissionForAssets(): void
    {
        $user = new User();
        $asset = $this->makeElement(Asset::class, $user, true, $calls, $saved);
        $rewritten = false;

        $service = $this->createService(
            assetServiceResolver: $this->makeEmpty(AssetServiceResolverInterface::class, [
                'rewriteIds' => static function (Asset $element, array $config) use (&$rewritten): Asset {
                    $rewritten = $config === ['object' => [14 => 13]];

                    return $element;
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $asset, $user);

        $this->assertSame([ElementPermissions::PUBLISH_PERMISSION], $calls);
        $this->assertTrue($rewritten);
        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    public function testReplaceElementUsageChecksSavePermissionForDataObjects(): void
    {
        $user = new User();
        $object = $this->makeElement(Concrete::class, $user, true, $calls, $saved);

        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static fn (ElementInterface $element) => $element,
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $object, $user);

        $this->assertSame([ElementPermissions::SAVE_PERMISSION], $calls);
        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    public function testReplaceElementUsageSkipsElementWithoutPermission(): void
    {
        $user = new User();
        $asset = $this->makeElement(Asset::class, $user, false, $calls, $saved);

        $service = $this->createService(
            assetServiceResolver: $this->makeEmpty(AssetServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('rewriteIds must not be called without permission');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $asset, $user);

        $this->assertSame([ElementPermissions::PUBLISH_PERMISSION], $calls);
        $this->assertFalse($saved);
    }

    /**
     * GHSA-pg5f-74vr-w237: the rewrite must not happen without view access on the source.
     *
     * @throws Exception
     */
    public function testReplaceElementUsageSkipsRewriteWhenSourceIsNotViewable(): void
    {
        $user = new User();
        $asset = $this->makeElement(Asset::class, $user, true, $calls, $saved);

        $service = $this->createService(
            assetServiceResolver: $this->makeEmpty(AssetServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('rewriteIds must not be called without view access on the source');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, viewAllowed: false), $this->makeObject(13), $asset, $user);

        $this->assertSame([], $calls);
        $this->assertFalse($saved);
    }

    /**
     * @throws Exception
     */
    public function testReplaceElementUsageSkipsRewriteWhenTargetIsNotViewable(): void
    {
        $user = new User();
        $asset = $this->makeElement(Asset::class, $user, true, $calls, $saved);

        $service = $this->createService(
            assetServiceResolver: $this->makeEmpty(AssetServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('rewriteIds must not be called without view access on the target');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13, viewAllowed: false), $asset, $user);

        $this->assertSame([], $calls);
        $this->assertFalse($saved);
    }

    /**
     * GHSA-wq75-wg7c-5x25: saving a published element changes it live and needs publish permission.
     *
     * @throws Exception
     */
    public function testPublishedDataObjectWithoutPublishPermissionIsNotRewritten(): void
    {
        $dependent = $this->makeDependent(Concrete::class, ['save'], true, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('a published object must not be rewritten without publish permission');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $dependent, new User());

        $this->assertContains(ElementPermissions::PUBLISH_PERMISSION, $checks);
        $this->assertFalse($saved);
    }

    /**
     * @throws Exception
     */
    public function testUnpublishedDataObjectNeedsOnlySavePermission(): void
    {
        $dependent = $this->makeDependent(Concrete::class, ['save'], false, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static fn (ElementInterface $element): ElementInterface => $element,
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $dependent, new User());

        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    public function testPublishedPageWithoutPublishPermissionIsNotRewritten(): void
    {
        $this->assertDocumentNotRewritten(Page::class);
    }

    /**
     * @throws Exception
     */
    public function testPublishedLinkWithoutPublishPermissionIsNotRewritten(): void
    {
        $this->assertDocumentNotRewritten(Link::class);
    }

    /**
     * @throws Exception
     */
    public function testPublishedHardlinkWithoutPublishPermissionIsNotRewritten(): void
    {
        $this->assertDocumentNotRewritten(Hardlink::class);
    }

    /**
     * @throws Exception
     */
    public function testPublishedLinkWithPublishPermissionIsSaved(): void
    {
        $this->assertDocumentRewritten(Link::class, ['save', 'publish']);
    }

    /**
     * @throws Exception
     */
    public function testPublishedHardlinkWithPublishPermissionIsSaved(): void
    {
        $this->assertDocumentRewritten(Hardlink::class, ['save', 'publish']);
    }

    /**
     * Guard: folders have no publish state, only save is needed.
     *
     * @throws Exception
     */
    public function testFolderNeedsOnlySavePermission(): void
    {
        $this->assertDocumentRewritten(Folder::class, ['save']);
    }

    /**
     * Without a passed user and without a current user nothing may be rewritten or saved,
     * and the missing user must not escape as an exception.
     *
     * @throws Exception
     */
    public function testMissingUserSkipsRewriteWithoutException(): void
    {
        $dependent = $this->makeDependent(Link::class, ['save', 'publish'], true, $saved, $checks);
        $rewritten = false;
        $service = new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => static function (): never {
                    throw new UserNotFoundException();
                },
            ]),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(DocumentServiceResolverInterface::class, [
                'rewriteIds' => static function (ElementInterface $element) use (&$rewritten): ElementInterface {
                    $rewritten = true;

                    return $element;
                },
            ]),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $dependent);

        $this->assertFalse($rewritten);
        $this->assertFalse($saved);
    }

    /**
     * @param class-string<ElementInterface> $class
     *
     * @throws Exception
     */
    private function assertDocumentNotRewritten(string $class): void
    {
        $dependent = $this->makeDependent($class, ['save'], true, $saved, $checks);
        $service = $this->createDocumentService(static function (): never {
            self::fail('a published document must not be rewritten without publish permission');
        });

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $dependent, new User());

        $this->assertFalse($saved);
    }

    /**
     * @param class-string<ElementInterface> $class
     * @param string[] $granted
     *
     * @throws Exception
     */
    private function assertDocumentRewritten(string $class, array $granted): void
    {
        $dependent = $this->makeDependent($class, $granted, true, $saved, $checks);
        $service = $this->createDocumentService(
            static fn (ElementInterface $element, array $config): ElementInterface => $element
        );

        $service->replaceElementUsage($this->makeObject(14), $this->makeObject(13), $dependent, new User());

        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    private function createDocumentService(callable $rewriteIds): ElementUsageService
    {
        return new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(DocumentServiceResolverInterface::class, ['rewriteIds' => $rewriteIds]),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );
    }

    /**
     * @template T of ElementInterface
     *
     * @param class-string<T> $class
     * @param string[] $granted
     * @param array<int, string>|null $checks
     *
     * @param-out bool $saved
     * @param-out array<int, string> $checks
     *
     * @return T
     *
     * @throws Exception
     */
    private function makeDependent(
        string $class,
        array $granted,
        bool $published,
        ?bool &$saved = null,
        ?array &$checks = null
    ): ElementInterface {
        $saved = false;
        $checks = [];
        $element = null;

        $element = $this->makeEmpty($class, [
            'getId' => 6,
            'isPublished' => $published,
            'isAllowed' => static function (string $type) use (&$checks, $granted): bool {
                $checks[] = $type;

                return in_array($type, $granted, true);
            },
            'save' => static function () use (&$saved, &$element): ElementInterface {
                $saved = true;

                return $element;
            },
        ]);

        return $element;
    }

    /**
     * @throws Exception
     */
    private function createService(
        ?AssetServiceResolverInterface $assetServiceResolver = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
    ): ElementUsageService {
        return new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $assetServiceResolver ?? $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(DocumentServiceResolverInterface::class),
            $dataObjectServiceResolver ?? $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );
    }

    /**
     * @throws Exception
     */
    private function makeObject(int $id, bool $viewAllowed = true): Concrete
    {
        return $this->makeEmpty(Concrete::class, [
            'getId' => $id,
            'isAllowed' => static fn (string $type): bool => $viewAllowed,
        ]);
    }

    /**
     * @template T of ElementInterface
     *
     * @param class-string<T> $class
     * @param array<int, string>|null $calls
     *
     * @param-out array<int, string> $calls
     * @param-out bool $saved
     *
     * @return T
     *
     * @throws Exception
     */
    private function makeElement(
        string $class,
        User $expectedUser,
        bool $isAllowed,
        ?array &$calls = null,
        ?bool &$saved = null
    ): ElementInterface {
        $calls = [];
        $saved = false;
        $element = null;

        $element = $this->makeEmpty($class, [
            'getId' => 6,
            'isAllowed' => static function (string $type, ?User $user = null) use (
                &$calls,
                $expectedUser,
                $isAllowed
            ): bool {
                $calls[] = $type;

                return $isAllowed && $user === $expectedUser;
            },
            'save' => static function () use (&$saved, &$element): ElementInterface {
                $saved = true;

                return $element;
            },
        ]);

        return $element;
    }
}

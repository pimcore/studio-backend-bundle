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
use Pimcore\Bundle\GenericExecutionEngineBundle\Entity\JobRun;
use Pimcore\Bundle\StaticResolverBundle\Models\Asset\AssetServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\Hydrator\ElementUsageHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Element\MappedParameter\ReplaceAssignmentParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementUsageService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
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
use Pimcore\Model\UserInterface;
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
     * @throws Exception
     */
    public function testPublishedConcreteWithoutPublishPermissionIsNotRewritten(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Concrete::class, ['save'], true, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('rewriteIds must not be called without publish permission on a published element');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertFalse($saved);
    }

    /**
     * @throws Exception
     */
    public function testPublishedPageWithoutPublishPermissionIsNotRewritten(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Page::class, ['save'], true, $saved, $checks);
        $service = new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(DocumentServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('a published page must not be rewritten without publish permission');
                },
            ]),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertFalse($saved);
    }

    /**
     * @throws Exception
     */
    public function testPublishedConcreteWithPublishPermissionIsRewrittenAndSaved(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Concrete::class, ['save', 'publish'], true, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static fn (Concrete $element, array $config): Concrete => $element,
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    public function testUnpublishedConcreteNeedsOnlySavePermission(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Concrete::class, ['save'], false, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static fn (Concrete $element, array $config): Concrete => $element,
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertTrue($saved);
    }

    /**
     * @throws Exception
     */
    public function testPermissionChecksOnDependentCarryTheUser(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Concrete::class, ['save', 'publish'], true, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static fn (Concrete $element, array $config): Concrete => $element,
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertNotEmpty($checks);
        foreach ($checks as [$type, $checkedUser]) {
            $this->assertSame($user, $checkedUser, 'permission ' . $type . ' must be checked for the job owner');
        }
    }

    /**
     * @throws Exception
     */
    public function testDependentWithoutSavePermissionIsSkipped(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Concrete::class, [], false, $saved, $checks);
        $service = $this->createService(
            dataObjectServiceResolver: $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('rewriteIds must not be called without save permission');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertFalse($saved);
        $this->assertNotEmpty($checks);
        foreach ($checks as [, $checkedUser]) {
            $this->assertSame($user, $checkedUser);
        }
    }

    /**
     * @throws Exception
     */
    public function testAssetDependentIsCheckedWithPublishPermission(): void
    {
        $user = new User();
        $dependent = $this->makeCustomDependent(Asset::class, ['save'], true, $saved, $checks);
        $service = new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('an asset must not be rewritten with only the save permission');
                },
            ]),
            $this->makeEmpty(DocumentServiceResolverInterface::class),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, $user);

        $this->assertFalse($saved);
        $this->assertContains(['publish', $user], $checks);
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
     * @throws Exception
     */
    public function testMissingCurrentUserDoesNothing(): void
    {
        $dependent = $this->makeCustomDependent(Concrete::class, ['save', 'publish'], true, $saved, $checks);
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
            $this->makeEmpty(DocumentServiceResolverInterface::class),
            $this->makeEmpty(DataObjectServiceResolverInterface::class, [
                'rewriteIds' => static function (): never {
                    self::fail('nothing may be rewritten without a user');
                },
            ]),
        );

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent);

        $this->assertFalse($saved);
    }

    /**
     * @param class-string $class
     *
     * @throws Exception
     */
    private function assertDocumentNotRewritten(string $class): void
    {
        $dependent = $this->makeCustomDependent($class, ['save'], true, $saved, $checks);
        $service = $this->createDocumentService(static function (): never {
            self::fail('a published document must not be rewritten without publish permission');
        });

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, new User());

        $this->assertFalse($saved);
    }

    /**
     * @param class-string $class
     * @param string[] $granted
     *
     * @throws Exception
     */
    private function assertDocumentRewritten(string $class, array $granted): void
    {
        $dependent = $this->makeCustomDependent($class, $granted, true, $saved, $checks);
        $service = $this->createDocumentService(static fn (object $element, array $config): object => $element);

        $service->replaceElementUsage($this->makeObject(14, true), $this->makeObject(13, true), $dependent, new User());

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
     * @param class-string $class
     * @param string[] $granted
     *
     * @throws Exception
     */
    private function makeCustomDependent(
        string $class,
        array $granted,
        bool $published,
        ?bool &$saved,
        ?array &$checks
    ): object {
        $saved = false;
        $checks = [];
        $element = null;

        $element = $this->makeEmpty($class, [
            'getId' => 6,
            'isPublished' => $published,
            'isAllowed' => static function (string $type, ?User $user = null) use (&$checks, $granted): bool {
                $checks[] = [$type, $user];

                return in_array($type, $granted, true);
            },
            'save' => static function () use (&$saved, &$element): object {
                $saved = true;

                return $element;
            },
        ]);

        return $element;
    }

    /**
     * @dataProvider hiddenElementProvider
     *
     * @throws Exception
     */
    public function testReplaceJobIsNotCreatedForAHiddenSourceOrTarget(int $hiddenId): void
    {
        $agentCalled = false;
        $service = $this->createService(
            serviceResolver: $this->resolverOf([13, 14]),
            securityService: $this->securityHiding($hiddenId),
            jobExecutionAgent: $this->agentMarking($agentCalled),
        );

        try {
            $service->createReplaceUsageJobRun('object', 14, $this->replaceParameter(13));
            $this->fail('A hidden element must not be accepted');
        } catch (ForbiddenException) {
            $this->assertFalse($agentCalled);
        }
    }

    public static function hiddenElementProvider(): array
    {
        return ['hidden source' => [14], 'hidden target' => [13]];
    }

    /**
     * @dataProvider missingElementProvider
     *
     * @throws Exception
     */
    public function testReplaceJobIsNotCreatedForAMissingSourceOrTarget(array $existing): void
    {
        $agentCalled = false;
        $service = $this->createService(
            serviceResolver: $this->resolverOf($existing),
            securityService: $this->securityHiding(0),
            jobExecutionAgent: $this->agentMarking($agentCalled),
        );

        try {
            $service->createReplaceUsageJobRun('object', 14, $this->replaceParameter(13));
            $this->fail('A missing element must not be accepted');
        } catch (NotFoundException) {
            $this->assertFalse($agentCalled);
        }
    }

    public static function missingElementProvider(): array
    {
        return ['missing source' => [[13]], 'missing target' => [[14]]];
    }

    /**
     * @throws Exception
     */
    public function testReplaceJobChecksTheViewPermissionOfSourceAndTarget(): void
    {
        $checked = [];
        $service = $this->createService(
            serviceResolver: $this->resolverOf([13, 14]),
            securityService: $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => new User(),
                'hasElementPermission' => static function (
                    ElementInterface $element,
                    UserInterface $user,
                    string $permission
                ) use (&$checked): void {
                    $checked[] = [$element->getId(), $permission];
                },
            ]),
            jobExecutionAgent: $this->makeEmpty(JobExecutionAgentInterface::class, [
                'startJobExecution' => $this->makeEmpty(JobRun::class, ['getId' => 77]),
            ]),
        );

        $this->assertSame(77, $service->createReplaceUsageJobRun('object', 14, $this->replaceParameter(13)));
        $this->assertSame([[14, 'view'], [13, 'view']], $checked);
    }

    private function replaceParameter(int $targetId): ReplaceAssignmentParameter
    {
        return new ReplaceAssignmentParameter('object', $targetId, []);
    }

    /**
     * @param int[] $existing
     *
     * @throws Exception
     */
    private function resolverOf(array $existing): ServiceResolverInterface
    {
        return $this->makeEmpty(ServiceResolverInterface::class, [
            'getElementById' => fn (string $type, int $id): ?ElementInterface => in_array($id, $existing, true)
                ? $this->makeObject($id)
                : null,
        ]);
    }

    /**
     * @throws Exception
     */
    private function securityHiding(int $hiddenId): SecurityServiceInterface
    {
        return $this->makeEmpty(SecurityServiceInterface::class, [
            'getCurrentUser' => new User(),
            'hasElementPermission' => static function (ElementInterface $element) use ($hiddenId): void {
                if ($element->getId() === $hiddenId) {
                    throw new ForbiddenException('You dont have view permission');
                }
            },
        ]);
    }

    /**
     * @throws Exception
     */
    private function agentMarking(bool &$called): JobExecutionAgentInterface
    {
        return $this->makeEmpty(JobExecutionAgentInterface::class, [
            'startJobExecution' => static function () use (&$called): void {
                $called = true;
            },
        ]);
    }

    /**
     * @throws Exception
     */
    private function createService(
        ?AssetServiceResolverInterface $assetServiceResolver = null,
        ?DataObjectServiceResolverInterface $dataObjectServiceResolver = null,
        ?ServiceResolverInterface $serviceResolver = null,
        ?SecurityServiceInterface $securityService = null,
        ?JobExecutionAgentInterface $jobExecutionAgent = null,
    ): ElementUsageService {
        return new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $serviceResolver ?? $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(ElementUsageHydratorInterface::class),
            $securityService ?? $this->makeEmpty(SecurityServiceInterface::class),
            $jobExecutionAgent ?? $this->makeEmpty(JobExecutionAgentInterface::class),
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

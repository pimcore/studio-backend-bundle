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
use Pimcore\Bundle\StudioBackendBundle\Element\MappedParameter\UsageParameter;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ElementUsage;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ElementUsageItem;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementUsageService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementUsageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Dependency;
use Pimcore\Model\Document\Folder;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_slice;
use function count;
use function in_array;

/**
 * @internal
 */
final class ElementUsageServiceTest extends Unit
{
    private const int USAGE_TARGET_ID = 9999;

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
     * Earlier visible items must not be lost when a later batch is filtered, and the page is filled up.
     *
     * @throws Exception
     */
    public function testGetUsagesFillsThePageWithVisibleItemsOnly(): void
    {
        $usages = $this->getUsages(range(1, 14), range(1, 8), new UsageParameter(1, 5));

        $this->assertSame([9, 10, 11, 12, 13], $this->idsOf($usages));
        $this->assertTrue($usages->isHasHidden());
        $this->assertSame(14, $usages->getTotalCount());
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesReturnsAllVisibleItemsWhenFewerThanThePage(): void
    {
        $usages = $this->getUsages(range(1, 14), range(1, 8), new UsageParameter(1, 50));

        $this->assertSame([9, 10, 11, 12, 13, 14], $this->idsOf($usages));
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesWithoutHiddenItemsSetsNoHiddenFlag(): void
    {
        $usages = $this->getUsages(range(1, 7), [], new UsageParameter(1, 5));

        $this->assertSame([1, 2, 3, 4, 5], $this->idsOf($usages));
        $this->assertFalse($usages->isHasHidden());
    }

    /**
     * Pages are cut from the visible list: no item twice and none missing.
     *
     * @throws Exception
     */
    public function testGetUsagesPagesContinueWithoutOverlapOrGap(): void
    {
        $ids = range(1, 20);
        $hidden = [1, 2, 3, 5, 8, 9, 13, 14, 15];
        $visible = array_values(array_diff($ids, $hidden));

        $collected = [];
        for ($page = 1; $page <= 5; $page++) {
            $pageIds = $this->idsOf($this->getUsages($ids, $hidden, new UsageParameter($page, 3)));
            $this->assertSame(array_slice($visible, ($page - 1) * 3, 3), $pageIds, 'page ' . $page);
            $collected = [...$collected, ...$pageIds];
        }

        $this->assertSame($visible, $collected);
    }

    /**
     * More dependency rows than one scan batch: the scan goes on over the batches.
     *
     * @throws Exception
     */
    public function testGetUsagesScansSeveralBatches(): void
    {
        $ids = range(1, 250);
        $hidden = range(1, 150);

        $usages = $this->getUsages($ids, $hidden, new UsageParameter(2, 5), [], $offsets);

        $this->assertSame([156, 157, 158, 159, 160], $this->idsOf($usages));
        $this->assertSame([0, 100], $offsets);
    }

    /**
     * The total counts dependency rows whose source is gone, the listing never returns them.
     *
     * @throws Exception
     */
    public function testGetUsagesEndsWhenFewerRowsThanTheTotalExist(): void
    {
        $usages = $this->getUsages(range(1, 14), [], new UsageParameter(1, 50), [15], $offsets);

        $this->assertSame(range(1, 14), $this->idsOf($usages));
        $this->assertSame(15, $usages->getTotalCount());
        $this->assertLessThanOrEqual(2, count($offsets));
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesWithOnlyMissingSourcesTerminates(): void
    {
        $usages = $this->getUsages([], [], new UsageParameter(1, 10), [1, 2, 3], $offsets);

        $this->assertSame([], $this->idsOf($usages));
        $this->assertSame(3, $usages->getTotalCount());
        $this->assertSame([0], $offsets);
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesPageBeyondTheEndIsEmpty(): void
    {
        $usages = $this->getUsages(range(1, 6), [1, 2], new UsageParameter(3, 2));

        $this->assertSame([], $this->idsOf($usages));
        $this->assertTrue($usages->isHasHidden());
    }

    /**
     * A page that starts behind the number of dependency rows cannot hold anything: no row is read at all.
     *
     * @throws Exception
     */
    public function testGetUsagesPageBehindTheTotalReadsNothing(): void
    {
        $usages = $this->getUsages(
            range(1, 6),
            [1, 2],
            new UsageParameter(100000, ElementUsageServiceInterface::MAX_PAGE_SIZE),
            [],
            $offsets
        );

        $this->assertSame([], $this->idsOf($usages));
        $this->assertSame([], $offsets);
        $this->assertSame(6, $usages->getTotalCount());
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesWithoutDependenciesIsEmpty(): void
    {
        $usages = $this->getUsages([], [], new UsageParameter());

        $this->assertSame([], $this->idsOf($usages));
        $this->assertFalse($usages->isHasHidden());
        $this->assertSame(0, $usages->getTotalCount());
    }

    /**
     * @throws Exception
     */
    public function testGetUsagesPassesTheSortingToTheQuery(): void
    {
        $sorting = null;
        $element = $this->makeEmpty(Concrete::class, [
            'getDependencies' => $this->makeEmpty(Dependency::class, [
                'getRequiredByTotalCount' => 1,
                'getRequiredByWithPath' => static function (
                    int $offset,
                    int $limit,
                    ?string $sortBy,
                    ?string $sortOrder
                ) use (&$sorting): array {
                    $sorting = [$sortBy, $sortOrder];

                    return [];
                },
            ]),
        ]);

        $this->createUsageService($element, [])
            ->getUsages('data-object', self::USAGE_TARGET_ID, new UsageParameter(1, 5, 'path', 'DESC'));

        $this->assertSame(['path', 'DESC'], $sorting);
    }

    /**
     * @throws Exception
     */
    public function testUsageParameterRejectsNonPositivePage(): void
    {
        foreach ([0, -2] as $page) {
            try {
                new UsageParameter($page, 10);
                $this->fail('page ' . $page . ' must be rejected');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
    }

    /**
     * @throws Exception
     */
    public function testUsageParameterRejectsPageSizeOutsideTheLimits(): void
    {
        foreach ([0, -3, ElementUsageServiceInterface::MAX_PAGE_SIZE + 1] as $pageSize) {
            try {
                new UsageParameter(1, $pageSize);
                $this->fail('pageSize ' . $pageSize . ' must be rejected');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(422, $exception->getStatusCode());
            }
        }
    }

    /**
     * @throws Exception
     */
    public function testUsageParameterAcceptsTheLimits(): void
    {
        $this->assertSame(1, (new UsageParameter(1, 1))->getPageSize());
        $this->assertSame(
            ElementUsageServiceInterface::MAX_PAGE_SIZE,
            (new UsageParameter(1, ElementUsageServiceInterface::MAX_PAGE_SIZE))->getPageSize()
        );
        $this->assertSame(50, (new UsageParameter())->getPageSize());
    }

    /**
     * @param array<int, int> $existingIds ids of the sources that exist, in listing order
     * @param array<int, int> $hiddenIds ids of the sources the user may not list
     * @param array<int, int> $missingIds ids counted by the total whose source no longer exists
     *
     * @param-out array<int, int> $queryOffsets
     *
     * @throws Exception
     */
    private function getUsages(
        array $existingIds,
        array $hiddenIds,
        UsageParameter $parameter,
        array $missingIds = [],
        ?array &$queryOffsets = null
    ): ElementUsage {
        $total = count($existingIds) + count($missingIds);
        $queries = [];
        $element = $this->makeEmpty(Concrete::class, [
            'getDependencies' => $this->makeEmpty(Dependency::class, [
                'getRequiredByTotalCount' => $total,
                'getRequiredByWithPath' => static function (
                    int $offset,
                    int $limit
                ) use ($existingIds, &$queries): array {
                    // Like the core query: the joined rows are cut, never more than the existing ones.
                    self::assertLessThan(20, count($queries), 'the listing does not stop');
                    $queries[] = $offset;

                    return array_map(
                        static fn (int $id): array => ['id' => $id, 'type' => 'object'],
                        array_slice($existingIds, $offset, $limit)
                    );
                },
            ]),
        ]);

        $usages = $this->createUsageService($element, $hiddenIds)
            ->getUsages('data-object', self::USAGE_TARGET_ID, $parameter);
        $queryOffsets = $queries;

        return $usages;
    }

    /**
     * @param array<int, int> $hiddenIds
     *
     * @throws Exception
     */
    private function createUsageService(Concrete $element, array $hiddenIds): ElementUsageService
    {
        return new ElementUsageService(
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class, [
                'getElementById' => fn (string $type, int $id): ElementInterface => match ($id) {
                    self::USAGE_TARGET_ID => $element,
                    default => $this->makeEmpty(Concrete::class, [
                        'getId' => $id,
                        'isAllowed' => static fn (string $permission): bool => !in_array($id, $hiddenIds, true),
                    ]),
                },
            ]),
            $this->makeEmpty(ElementUsageHydratorInterface::class, [
                'hydrateUsageItem' => static fn (ElementInterface $item): ElementUsageItem => new ElementUsageItem(
                    $item->getId(),
                    'data-object',
                    '/usage/' . $item->getId()
                ),
                'hydrateUsage' => static fn (
                    array $items,
                    bool $hasHidden,
                    int $total
                ): ElementUsage => new ElementUsage($items, $hasHidden, $total),
            ]),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(JobExecutionAgentInterface::class),
            $this->makeEmpty(AssetServiceResolverInterface::class),
            $this->makeEmpty(DocumentServiceResolverInterface::class),
            $this->makeEmpty(DataObjectServiceResolverInterface::class),
        );
    }

    /**
     * @return array<int, int>
     */
    private function idsOf(ElementUsage $usages): array
    {
        return array_map(static fn (ElementUsageItem $item): int => $item->getId(), $usages->getData());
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

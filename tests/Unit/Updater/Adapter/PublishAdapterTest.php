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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Updater\Adapter;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\MockObject;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Updater\Adapter\PublishAdapter;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\Loader\TaggedIteratorAdapter;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementPermissions;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use function dirname;

/**
 * @internal
 */
final class PublishAdapterTest extends Unit
{
    private const string FIELD = 'published';

    private MockObject&SecurityServiceInterface $securityService;

    private PublishAdapter $adapter;

    protected function _before(): void
    {
        $this->securityService = $this->createMock(SecurityServiceInterface::class);
        $this->securityService->method('getCurrentUser')->willReturn($this->createMock(UserInterface::class));
        $this->adapter = new PublishAdapter($this->securityService);
    }

    public function testIsRegisteredAsUpdateAdapterOnly(): void
    {
        $container = new ContainerBuilder();
        $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 4) . '/config'));
        $loader->load('updater.yaml');

        $this->assertArrayHasKey(
            PublishAdapter::class,
            $container->findTaggedServiceIds(TaggedIteratorAdapter::ADAPTER_TAG)
        );

        // The services are autoconfigured, so the attribute must not add them to another adapter list.
        $tags = array_map(
            static fn (ReflectionAttribute $attribute): string => $attribute->getArguments()[0],
            (new ReflectionClass(PublishAdapter::class))->getAttributes(AutoconfigureTag::class)
        );
        $this->assertSame([TaggedIteratorAdapter::ADAPTER_TAG], $tags);
    }

    /**
     * @dataProvider stateChanges
     *
     * @param class-string<Concrete|Page|DocumentFolder> $class
     */
    public function testAppliesTheNewStateWithTheMatchingPermission(string $class, bool $published): void
    {
        $element = $this->element($class, !$published);

        $this->securityService->expects($this->once())
            ->method('hasElementPermission')
            ->with(
                $element,
                $this->anything(),
                $published ? ElementPermissions::PUBLISH_PERMISSION : ElementPermissions::UNPUBLISH_PERMISSION
            );

        $this->adapter->update($element, [self::FIELD => $published]);

        $this->assertSame($published, $element->isPublished());
    }

    /**
     * @return array<string, array{0: class-string, 1: bool}>
     */
    public static function stateChanges(): array
    {
        return [
            'publish data object' => [Concrete::class, true],
            'unpublish data object' => [Concrete::class, false],
            'publish page' => [Page::class, true],
            'unpublish page' => [Page::class, false],
            'publish document folder' => [DocumentFolder::class, true],
            'unpublish document folder' => [DocumentFolder::class, false],
        ];
    }

    public function testUnpublishingADataObjectSkipsTheMandatoryCheck(): void
    {
        $element = $this->element(Concrete::class, true);

        $this->adapter->update($element, [self::FIELD => false]);

        $this->assertTrue($element->getOmitMandatoryCheck());
    }

    /**
     * @dataProvider untouchedStates
     */
    public function testLeavesTheElementAloneWithoutAChange(bool $current, array $data): void
    {
        $element = $this->element(Page::class, $current);
        $this->securityService->expects($this->never())->method('hasElementPermission');

        $this->adapter->update($element, $data);

        $this->assertSame($current, $element->isPublished());
    }

    /**
     * @return array<string, array{0: bool, 1: array<string, mixed>}>
     */
    public static function untouchedStates(): array
    {
        return [
            'field missing, published' => [true, []],
            'field missing, unpublished' => [false, []],
            'null, published' => [true, [self::FIELD => null]],
            'null, unpublished' => [false, [self::FIELD => null]],
            'already published' => [true, [self::FIELD => true]],
            'already unpublished' => [false, [self::FIELD => false]],
        ];
    }

    /**
     * @dataProvider booleanValues
     */
    public function testKeepsTheStateWhenThePermissionIsMissing(bool $published): void
    {
        $element = $this->element(Page::class, !$published);
        $this->securityService->method('hasElementPermission')->willThrowException(new ForbiddenException());

        try {
            $this->adapter->update($element, [self::FIELD => $published]);
            $this->fail('Expected a ForbiddenException');
        } catch (ForbiddenException) {
            $this->assertSame(!$published, $element->isPublished());
        }
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function booleanValues(): array
    {
        return ['publish' => [true], 'unpublish' => [false]];
    }

    public function testRefusesANonBooleanValue(): void
    {
        $element = $this->element(Page::class, false);

        $this->expectException(ElementSavingFailedException::class);

        $this->adapter->update($element, [self::FIELD => 'true']);
    }

    public function testIgnoresElementsWithoutAPublishedState(): void
    {
        $this->securityService->expects($this->never())->method('hasElementPermission');

        $this->adapter->update($this->createMock(ElementInterface::class), [self::FIELD => true]);
    }

    /**
     * A real element, so the state is what the element reports; only the database bound method is replaced.
     * Pending drafts stay: the element is not saved yet when the adapter runs.
     *
     * @param class-string<Concrete|Page|DocumentFolder> $class
     */
    private function element(string $class, bool $published): Concrete|Page|DocumentFolder
    {
        $element = $this->createPartialMock($class, ['deleteAutoSaveVersions']);
        $element->expects($this->never())->method('deleteAutoSaveVersions');
        $element->setId(42);
        $element->setPublished($published);

        return $element;
    }
}

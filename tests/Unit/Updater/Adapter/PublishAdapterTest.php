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
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Updater\Adapter\PublishAdapter;
use Pimcore\Bundle\StudioBackendBundle\Updater\Service\Loader\TaggedIteratorAdapter;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document\Folder as DocumentFolder;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Element\ElementInterface;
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

    private PublishAdapter $adapter;

    protected function _before(): void
    {
        $this->adapter = new PublishAdapter();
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
    public function testAppliesTheNewState(string $class, bool $published): void
    {
        $element = $this->element($class, !$published);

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

    /**
     * @dataProvider plainSaves
     */
    public function testAppliesTheFieldOnAPlainSave(array $data): void
    {
        $element = $this->element(Page::class, false);

        $this->adapter->update($element, $data + [self::FIELD => true]);

        $this->assertTrue($element->isPublished());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function plainSaves(): array
    {
        return [
            'no task' => [[]],
            'null task' => [['task' => null]],
            'save task' => [['task' => 'save']],
        ];
    }

    /**
     * The task decides the state: a draft or an autosave must not carry the field.
     *
     * @dataProvider otherTasks
     */
    public function testIgnoresTheFieldWithAnotherTask(string $task): void
    {
        foreach ([true, false] as $published) {
            $element = $this->element(Page::class, !$published);

            $this->adapter->update($element, [self::FIELD => $published, 'task' => $task]);

            $this->assertSame(!$published, $element->isPublished());
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherTasks(): array
    {
        return [
            'version' => ['version'],
            'autoSave' => ['autoSave'],
            'publish' => ['publish'],
            'unpublish' => ['unpublish'],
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

    public function testRefusesANonBooleanValue(): void
    {
        $element = $this->element(Page::class, false);

        $this->expectException(ElementSavingFailedException::class);

        $this->adapter->update($element, [self::FIELD => 'true']);
    }

    public function testIgnoresElementsWithoutAPublishedState(): void
    {
        $element = $this->createMock(ElementInterface::class);
        $element->expects($this->never())->method($this->anything());

        $this->adapter->update($element, [self::FIELD => true]);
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

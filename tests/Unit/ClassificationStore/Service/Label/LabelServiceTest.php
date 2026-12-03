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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\Label;

use Closure;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\CollectionRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\GroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\KeyRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\StoreRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\Configuration\SubGroupRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelDetail;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelsUpdate;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\Label\LabelWrite;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelEntityResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\LabelService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use function array_map;

/**
 * The write path of a classification store label: what reaches storage, what a language that
 * carries no text means, and what is refused before anything is written.
 *
 * @internal
 */
final class LabelServiceTest extends Unit
{
    private const int ENTITY_ID = 42;

    private const string KEY_TYPE = 'key';

    private const string LANGUAGE_DE = 'de';

    private const string LANGUAGE_EN = 'en';

    private const string LANGUAGE_UNCONFIGURED = 'es_MX';

    private const string TITLE_DE = 'Gewicht';

    private const string DESCRIPTION_DE = 'Das Gewicht in Kilogramm';

    private InMemoryLabelStorage $storage;

    protected function _before(): void
    {
        $this->storage = new InMemoryLabelStorage();
    }

    public function testEveryLanguageOfTheBodyIsStoredInOneCall(): void
    {
        $labels = $this->createService()->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, self::TITLE_DE, self::DESCRIPTION_DE),
            new LabelWrite(self::LANGUAGE_EN, 'Weight'),
        ]))->getLabels();

        $this->assertSame(
            [self::LANGUAGE_DE, self::LANGUAGE_EN],
            array_map(static fn (LabelDetail $label): string => $label->getLanguage(), $labels)
        );
        $this->assertSame(self::TITLE_DE, $labels[0]->getTitle());
        $this->assertSame(self::DESCRIPTION_DE, $labels[0]->getDescription());
        $this->assertSame('Weight', $labels[1]->getTitle());
        $this->assertNull($labels[1]->getDescription(), 'a title alone leaves the description unstored');
    }

    /**
     * The resolver skips a row whose field is empty, so storing one would read as a written
     * translation while changing nothing. An entry carrying no text means "fall back again", and
     * that is a row that is gone.
     */
    public function testALanguageWithNeitherTitleNorDescriptionIsRemovedRatherThanStoredEmpty(): void
    {
        $this->storage->seed(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_DE, self::TITLE_DE, null);

        $labels = $this->createService()->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, '', ''),
        ]))->getLabels();

        $this->assertSame([], $labels);
        $this->assertSame(
            [['method' => 'write', 'key' => 'key/42/de', 'title' => null, 'description' => null]],
            $this->storage->getCalls(),
            'the empty texts reach storage as absent, so no row can carry an empty string'
        );
    }

    public function testTextThatIsOnlyWhitespaceIsNoTextAtAll(): void
    {
        $this->storage->seed(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_DE, self::TITLE_DE, null);

        $labels = $this->createService()->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, '   ', "\n\t"),
        ]))->getLabels();

        $this->assertSame([], $labels);
    }

    public function testALanguageTheBodyDoesNotNameIsLeftAsItStands(): void
    {
        $this->storage->seed(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_EN, 'Weight', null);

        $labels = $this->createService()->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, self::TITLE_DE),
        ]))->getLabels();

        $this->assertSame(
            [self::LANGUAGE_DE, self::LANGUAGE_EN],
            array_map(static fn (LabelDetail $label): string => $label->getLanguage(), $labels)
        );
        $this->assertSame('Weight', $labels[1]->getTitle());
    }

    /**
     * The locale is data, not a setting: a label written for one the installation has not enabled
     * yet is kept and simply not reached until it is, which is what the shipped resolver promises.
     */
    public function testALocaleTheInstallationHasNotEnabledIsStoredAndReadBack(): void
    {
        $service = $this->createService();
        $written = $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_UNCONFIGURED, 'Peso'),
        ]));

        // read back through a second write that names nothing, so the row is what the table holds
        $labels = $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate())->getLabels();
        $this->assertEquals($written->getLabels(), $labels);

        $this->assertSame([self::LANGUAGE_UNCONFIGURED], array_map(
            static fn (LabelDetail $label): string => $label->getLanguage(),
            $labels
        ));
        $this->assertSame('Peso', $labels[0]->getTitle());
    }

    public function testAnUnknownEntityTypeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createService()->updateLabels(
            'variant',
            self::ENTITY_ID,
            new LabelsUpdate([new LabelWrite(self::LANGUAGE_DE, self::TITLE_DE)])
        );
    }

    /**
     * The label table carries no foreign key and the model writes for any id, so the entity is
     * confirmed here or a label outlives nothing.
     */
    public function testAnEntityThatDoesNotExistCarriesNoLabel(): void
    {
        $this->expectException(NotFoundException::class);

        $this->createService(entityExists: false)->updateLabels(
            self::KEY_TYPE,
            self::ENTITY_ID,
            new LabelsUpdate([new LabelWrite(self::LANGUAGE_DE, self::TITLE_DE)])
        );
    }

    public function testClearingALanguageLeavesTheOtherLanguagesAlone(): void
    {
        $this->storage->seed(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_DE, self::TITLE_DE, null);
        $this->storage->seed(LabelEntityType::Key, self::ENTITY_ID, self::LANGUAGE_EN, 'Weight', null);

        $service = $this->createService();
        // an entry with no text is how a language is stopped; the storage drops the row
        $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_DE, ''),
        ]));

        $this->assertSame(
            [self::LANGUAGE_EN],
            array_map(
                static fn (LabelDetail $label): string => $label->getLanguage(),
                $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate())->getLabels()
            )
        );
    }

    /**
     * The caller asked for the language to fall back, and it already does.
     */
    public function testClearingALanguageThatCarriesNoLabelIsNotAnError(): void
    {
        $service = $this->createService();
        $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate([
            new LabelWrite(self::LANGUAGE_UNCONFIGURED, ''),
        ]));

        $this->assertSame(
            [],
            $service->updateLabels(self::KEY_TYPE, self::ENTITY_ID, new LabelsUpdate())->getLabels()
        );
    }

    /**
     * Every level is addressable, so the dialog is the same one wherever it is opened from.
     */
    public function testEveryEntityTypeResolvesToItsOwnConfiguration(): void
    {
        $service = $this->createService();

        foreach (LabelEntityType::cases() as $entityType) {
            $labels = $service->updateLabels($entityType->value, self::ENTITY_ID, new LabelsUpdate([
                new LabelWrite(self::LANGUAGE_DE, self::TITLE_DE),
            ]));

            $this->assertSame($entityType->value, $labels->getEntityType());
            $this->assertSame(self::ENTITY_ID, $labels->getEntityId());
            $this->assertSame(self::TITLE_DE, $labels->getLabels()[0]->getTitle());
        }
    }

    private function createService(bool $entityExists = true): LabelService
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('transactional')
            ->willReturnCallback(static fn (Closure $work): mixed => $work());

        return new LabelService(
            $this->createEntityResolver($entityExists),
            $this->storage,
            $connection
        );
    }

    private function createEntityResolver(bool $entityExists): LabelEntityResolver
    {
        return new LabelEntityResolver(
            $this->createRepository(StoreRepositoryInterface::class, new StoreConfig(), $entityExists),
            $this->createRepository(CollectionRepositoryInterface::class, new CollectionConfig(), $entityExists),
            $this->createRepository(GroupRepositoryInterface::class, new GroupConfig(), $entityExists),
            $this->createRepository(SubGroupRepositoryInterface::class, new SubGroupConfig(), $entityExists),
            $this->createRepository(KeyRepositoryInterface::class, new KeyConfig(), $entityExists),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $repository
     *
     * @return T
     */
    private function createRepository(string $repository, object $config, bool $entityExists): object
    {
        $mock = $this->createMock($repository);
        $method = $mock->method('getById');

        if ($entityExists) {
            $method->willReturn($config);
        } else {
            $method->willThrowException(new NotFoundException('key configuration', self::ENTITY_ID));
        }

        return $mock;
    }
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Hydrator;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Hydrator\KeyGroupRelationHydrator;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\KeyGroupRelation;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyFilterResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\LabelResolverMockTrait;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\MultiValueServiceResolver;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation as CoreKeyGroupRelation;

/**
 * The label a relations row is shown under. The row carries the technical key name only - core's
 * relation listing selects the key's title column and then drops it, because the relation model has
 * no property for it - so a caller rendering a row had nothing but `height` to show.
 *
 * @internal
 */
final class KeyTitlePublicationTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 7;

    public function testTheKeysOwnTitleIsPublishedBesideItsName(): void
    {
        $hydrated = $this->hydrate($this->createKeyConfig(self::KEY_ID, 'height', 'Height'));

        $this->assertSame('height', $hydrated->getKeyName());
        $this->assertSame('Height', $hydrated->getKeyTitle());
    }

    public function testAStoredLabelOfTheLabelLanguageWinsOverTheOwnTitle(): void
    {
        $hydrated = $this->hydrate(
            $this->createKeyConfig(self::KEY_ID, 'height', 'Height'),
            [self::KEY_ID => ['de' => 'Höhe', 'en' => 'Height']],
            'de'
        );

        $this->assertSame('Höhe', $hydrated->getKeyTitle());
    }

    public function testAKeyWithoutATitleFallsBackToItsNameRatherThanToNothing(): void
    {
        $hydrated = $this->hydrate($this->createKeyConfig(self::KEY_ID, 'height'));

        $this->assertSame(
            'height',
            $hydrated->getKeyTitle(),
            'the resolver ends on the technical name, so a caller never has to repeat that fallback'
        );
    }

    public function testARelationWhoseKeyCannotBeResolvedPublishesNoTitle(): void
    {
        $hydrated = $this->hydrate(null);

        $this->assertNull(
            $hydrated->getKeyTitle(),
            'a key the configuration no longer carries has no title to report, and must not guess one'
        );
    }

    /**
     * The key configuration is handed in, the way the listing hands in the one it read for the whole
     * page; null is a relation whose key the configuration no longer carries.
     *
     * @param array<int, array<string, string>> $labels
     */
    private function hydrate(
        ?KeyConfig $keyConfig,
        array $labels = [],
        string $userLanguage = 'en'
    ): KeyGroupRelation {
        $hydrator = new KeyGroupRelationHydrator(
            $this->createMock(KeyFilterResolverInterface::class),
            $this->createLabelResolver($labels),
            $this->createLabelLanguageResolver($userLanguage, 'en'),
            new KeyQualifierResolver(new MultiValueServiceResolver())
        );

        return $hydrator->hydrate($this->relation(), $this->groupConfig(), null, $keyConfig);
    }

    private function relation(): CoreKeyGroupRelation
    {
        $relation = new CoreKeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setName('height');

        return $relation;
    }

    private function groupConfig(): GroupConfig
    {
        $groupConfig = new GroupConfig();
        $groupConfig->setId(3);
        $groupConfig->setName('Dimensions');

        return $groupConfig;
    }
}

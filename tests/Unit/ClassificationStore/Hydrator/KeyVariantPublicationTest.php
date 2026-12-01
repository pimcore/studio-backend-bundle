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
use function array_map;
use function json_encode;

/**
 * The variants a `multiValue` key declares, on the relations listing the column pickers read.
 *
 * A column picker offers one entry per (group, key) off this listing, so without the declaration here it
 * can only ever add one column for a key whose values are a list of qualified entries - while the object
 * grid, which asks the layout endpoints instead, builds one column per variant. The listing already loads
 * the key configuration for the title, so the declaration costs it nothing.
 *
 * @internal
 */
final class KeyVariantPublicationTest extends Unit
{
    use LabelResolverMockTrait;

    private const string MULTI_VALUE = 'multiValue';

    private const string METRIC = 'metric';

    public function testAMultiValueKeyPublishesItsDeclaredVariants(): void
    {
        $hydrated = $this->hydrate($this->keyConfig(self::MULTI_VALUE, [
            'variants' => [
                ['name' => self::METRIC, 'label' => 'Metric'],
                ['name' => 'imperial'],
            ],
        ]));

        $variants = $hydrated->getVariants();

        $this->assertNotNull($variants, 'a multiValue key declares variants, so the picker can offer them');
        $this->assertSame(
            [self::METRIC, 'imperial'],
            array_map(static fn ($variant): string => $variant->getName(), $variants),
            'the variants are published in the order the key declares them'
        );
        $this->assertSame(
            ['Metric', null],
            array_map(static fn ($variant): ?string => $variant->getLabel(), $variants),
            'a variant without a label of its own publishes none, rather than repeating its name'
        );
    }

    public function testTheDefaultVariantSlotIsPublishedBesideThem(): void
    {
        $hydrated = $this->hydrate($this->keyConfig(self::MULTI_VALUE, [
            'variants' => [['name' => self::METRIC]],
            'unqualifiedValue' => true,
            'unqualifiedValueLabel' => 'Standard',
        ]));

        $this->assertTrue($hydrated->getDefaultVariant());
        $this->assertSame('Standard', $hydrated->getDefaultVariantLabel());
    }

    public function testAMultiValueKeyWithoutDeclaredVariantsPublishesAnEmptyList(): void
    {
        $hydrated = $this->hydrate($this->keyConfig(self::MULTI_VALUE, ['variants' => []]));

        $this->assertSame(
            [],
            $hydrated->getVariants(),
            'the key declares none, which is not the same answer as "this key has no variant slots at all"'
        );
    }

    public function testAKeyOfAnyOtherTypePublishesNoVariants(): void
    {
        $hydrated = $this->hydrate($this->keyConfig('input', ['variants' => [['name' => self::METRIC]]]));

        $this->assertNull(
            $hydrated->getVariants(),
            'variants written into the blob of a key that is not multiValue declare nothing'
        );
        $this->assertNull($hydrated->getDefaultVariant());
        $this->assertNull($hydrated->getDefaultVariantLabel());
    }

    public function testARelationWithoutAKeyConfigurationPublishesNoVariants(): void
    {
        $hydrated = $this->hydrate(null);

        $this->assertNull($hydrated->getVariants());
        $this->assertNull($hydrated->getDefaultVariant());
    }

    private function hydrate(?KeyConfig $keyConfig): KeyGroupRelation
    {
        $hydrator = new KeyGroupRelationHydrator(
            $this->createMock(KeyFilterResolverInterface::class),
            $this->createLabelResolver(),
            $this->createLabelLanguageResolver('en', 'en'),
            new KeyQualifierResolver(new MultiValueServiceResolver())
        );

        return $hydrator->hydrate($this->relation(), $this->groupConfig(), null, $keyConfig);
    }

    private function keyConfig(string $type, array $definition): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId(4873);
        $keyConfig->setName('Test Variants');
        $keyConfig->setType($type);
        $keyConfig->setDefinition((string) json_encode($definition));

        return $keyConfig;
    }

    private function relation(): CoreKeyGroupRelation
    {
        $relation = new CoreKeyGroupRelation();
        $relation->setKeyId(4873);
        $relation->setName('Test Variants');

        return $relation;
    }

    private function groupConfig(): GroupConfig
    {
        $groupConfig = new GroupConfig();
        $groupConfig->setId(3);
        $groupConfig->setName('Rims');

        return $groupConfig;
    }
}

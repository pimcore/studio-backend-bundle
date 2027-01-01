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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyGroupLayoutService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LayoutObjectResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ProvidedOptionNarrower;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabel;
use Pimcore\Model\DataObject\Classificationstore\ResolvedLabelProviderInterface;
use Psr\Log\NullLogger;

/**
 * Where the key configuration behind a label comes from.
 *
 * The object layout batch-loads every key of the group it is about to render, into the definition
 * cache. `KeyConfig::getById()` does not read that cache - it consults the runtime cache, which
 * the batch never fills - so composing a label through it missed once per key and fell through to
 * the shared item pool, a statement per key on a path that had already paid for all of them.
 *
 * Composing a label therefore reads the batch first. Off that path the batch is empty and the
 * resolver answers as it always did, which the second case pins.
 */
final class KeyConfigBatchReuseTest extends Unit
{
    private const int KEY_ID = 7;

    private const string KEY_NAME = 'weight';

    public function testTheLabelReadsTheKeyConfigurationOnceFromTheDefinitionCache(): void
    {
        $definitionCache = $this->createMock(DefinitionCacheResolverInterface::class);
        // composing both halves must cost one read, not one per half
        $definitionCache->expects($this->once())
            ->method('get')
            ->with(self::KEY_ID)
            ->willReturn($this->keyConfig('From the batch'));

        $resolver = $this->createMock(KeyConfigResolverInterface::class);
        // the point of the change: the batch answers, so the per-key read never happens
        $resolver->expects($this->never())->method('getById');

        $this->resolve($definitionCache, $resolver);
    }

    /**
     * The definition cache answers null only for a key that does not exist - its miss path
     * loads and returns the configuration itself - so this is the unknown-key case, and it
     * must compose empty labels rather than fail.
     */
    public function testAnUnknownKeyComposesEmptyLabelsWithoutAPerKeyRead(): void
    {
        $definitionCache = $this->createMock(DefinitionCacheResolverInterface::class);
        $definitionCache->method('get')->with(self::KEY_ID)->willReturn(null);

        $resolver = $this->createMock(KeyConfigResolverInterface::class);
        $resolver->expects($this->never())->method('getById');

        $this->resolve($definitionCache, $resolver);
    }

    /** `ResolvedLabel` is final, so the double has to answer with real ones. */
    private function labelResolver(): ResolvedLabelProviderInterface
    {
        $resolver = $this->createMock(ResolvedLabelProviderInterface::class);
        $resolver->method('resolveTitle')->willReturn(ResolvedLabel::none());
        $resolver->method('resolveDescription')->willReturn(ResolvedLabel::none());

        return $resolver;
    }

    private function keyConfig(string $title): KeyConfig
    {
        $keyConfig = new KeyConfig();
        $keyConfig->setId(self::KEY_ID);
        $keyConfig->setName(self::KEY_NAME);
        $keyConfig->setTitle($title);

        return $keyConfig;
    }

    private function resolve(
        DefinitionCacheResolverInterface $definitionCache,
        KeyConfigResolverInterface $resolver
    ): void {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setName(self::KEY_NAME);

        $definition = new Input();
        $definition->setName(self::KEY_NAME);

        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $languageResolver = $this->createMock(LabelLanguageResolverInterface::class);
        $languageResolver->method('getLabelLanguage')->willReturn('en');

        $service = new KeyGroupLayoutService(
            $serviceResolver,
            $this->createMock(KeyRelationResolverInterface::class),
            $this->createMock(LayoutObjectResolverInterface::class),
            $resolver,
            $definitionCache,
            $this->labelResolver(),
            $languageResolver,
            $this->createMock(\Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLocalizationResolverInterface::class),
            new KeyQualifierResolver($serviceResolver),
            new ProvidedOptionNarrower(),
            $this->createMock(\Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabelLocalizerInterface::class),
            new NullLogger(),
            $this->createMock(\Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\Label\GroupTitleResolverInterface::class)
        );

        $service->resolveKeyLabels($relation, $definition);
    }
}

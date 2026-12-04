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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\DefinitionCacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\KeyConfigResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassificationStore\ServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ConcreteObjectResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\MappedParameter\LayoutParameter;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Schema\KeyLayout;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyGroupLayoutService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyLabels;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyQualifierResolver;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\KeyRelationResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\ProvidedOptionNarrower;
use Pimcore\Model\DataObject\ClassDefinition\Data;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Psr\Log\NullLogger;
use function json_encode;

/**
 * The tooltip a classification store key is laid out with is composed here, from the key's title and
 * its description. Before the label rows existed it was composed from the technical key name and the
 * description column, and the whole string was handed to the shared translations; what this fixes is
 * that a stored German description used to arrive glued to an English technical name, which no single
 * flag can describe.
 *
 * The first test below is the promise the rest is built on: an installation that has written no label
 * row composes the very string it composed before, character for character, so it renders unchanged.
 *
 * @internal
 */
final class KeyTooltipCompositionTest extends Unit
{
    use LabelResolverMockTrait;

    private const int KEY_ID = 11;

    private const int GROUP_ID = 3;

    private const string FIELD_NAME = 'classificationStore';

    private const string LANGUAGE = 'de';

    private const string DEFAULT_LANGUAGE = 'en';

    /**
     * The technical key name, which is what the definition blob carries and what this path has
     * always put in front of the separator.
     */
    private const string KEY_NAME = 'height';

    private const string OWN_DESCRIPTION = 'Height of the wheel';

    private const string STORED_TITLE = 'Bauhöhe';

    private const string STORED_DESCRIPTION = 'Höhe des Rades';

    private const string SEPARATOR = ' - ';

    /**
     * A tooltip a stored key definition declares itself, which the shared translations answer for.
     */
    private const string DEFINITION_TOOLTIP = 'field.help.height';

    /**
     * A title somebody typed into the key's own title column, which is stored but in no particular
     * language - the rung the composition must not take.
     */
    private const string COLUMN_TITLE = 'Bauhoehe (column)';

    /**
     * An installation with an empty `classificationstore_labels` table composes exactly what the
     * release before composed: the technical name, and the key's description appended behind it
     * where there is one. Nothing in the payload claims the string is translated.
     *
     * @throws Exception
     */
    public function testWithoutALabelRowTheTooltipIsTheOneComposedBefore(): void
    {
        $cases = [
            'no description at all' => ['', null, self::KEY_NAME],
            'a description column' => [
                self::OWN_DESCRIPTION,
                null,
                self::KEY_NAME . self::SEPARATOR . self::OWN_DESCRIPTION,
            ],
            'a title column as well' => [
                self::OWN_DESCRIPTION,
                self::COLUMN_TITLE,
                self::KEY_NAME . self::SEPARATOR . self::OWN_DESCRIPTION,
            ],
        ];

        foreach ($cases as $case => [$description, $columnTitle, $expected]) {
            $definition = $this->layoutDefinition($description, $columnTitle);

            $this->assertSame($expected, $definition->getTooltip(), $case);
            $this->assertSame(
                $expected,
                $this->tooltipAsComposedBefore($definition->getName(), $description),
                $case . ': the expectation is the expression this path carried before'
            );
            $this->assertFalse(
                $this->labelsOf($description, $columnTitle)->isTooltipTranslated(),
                $case . ': nothing stored is written in the requested language'
            );
        }
    }

    /**
     * Both halves stored for the language asked for: one German string, flagged as one.
     *
     * @throws Exception
     */
    public function testAStoredTitleAndDescriptionComposeOneTranslatedTooltip(): void
    {
        $labels = $this->labelsOf(
            self::OWN_DESCRIPTION,
            self::COLUMN_TITLE,
            [self::KEY_ID => [self::LANGUAGE => self::STORED_TITLE]],
            [self::KEY_ID => [self::LANGUAGE => self::STORED_DESCRIPTION]]
        );

        $this->assertSame(self::STORED_TITLE . self::SEPARATOR . self::STORED_DESCRIPTION, $labels->getTooltip());
        $this->assertTrue($labels->isTooltipTranslated());
    }

    /**
     * Half a label row composes a half translated string, and that is precisely what may not be
     * reported as translated - whichever half is missing.
     *
     * @throws Exception
     */
    public function testHalfALabelRowIsNotReportedAsTranslated(): void
    {
        $titleOnly = $this->labelsOf(
            self::OWN_DESCRIPTION,
            null,
            [self::KEY_ID => [self::LANGUAGE => self::STORED_TITLE]]
        );

        $this->assertSame(self::STORED_TITLE . self::SEPARATOR . self::OWN_DESCRIPTION, $titleOnly->getTooltip());
        $this->assertFalse($titleOnly->isTooltipTranslated());

        $descriptionOnly = $this->labelsOf(
            self::OWN_DESCRIPTION,
            null,
            [],
            [self::KEY_ID => [self::LANGUAGE => self::STORED_DESCRIPTION]]
        );

        $this->assertSame(
            self::KEY_NAME . self::SEPARATOR . self::STORED_DESCRIPTION,
            $descriptionOnly->getTooltip(),
            'a description alone leaves the technical name in front of it'
        );
        $this->assertFalse($descriptionOnly->isTooltipTranslated());
    }

    /**
     * A key whose stored definition brings a tooltip of its own keeps it - the composition never
     * replaces one - so the composed string is not what the editor renders and the flag stays false.
     *
     * @throws Exception
     */
    public function testADefinitionTooltipIsKeptAndNotReportedAsTranslated(): void
    {
        $relation = $this->relation(self::OWN_DESCRIPTION);
        $service = $this->service(
            $relation,
            self::COLUMN_TITLE,
            self::OWN_DESCRIPTION,
            [self::KEY_ID => [self::LANGUAGE => self::STORED_TITLE]],
            [self::KEY_ID => [self::LANGUAGE => self::STORED_DESCRIPTION]],
            null,
            self::DEFINITION_TOOLTIP
        );

        $definition = $service->getLayoutDefinition($relation, self::FIELD_NAME);

        $this->assertSame(self::DEFINITION_TOOLTIP, $definition->getTooltip());
        $this->assertFalse($service->resolveKeyLabels($relation, $definition)->isTooltipTranslated());
    }

    /**
     * What the single key endpoint publishes: the resolved description rather than the key's own
     * column, and a flag beside it saying whether a label row supplied it.
     *
     * @throws Exception
     */
    public function testTheKeyLayoutPublishesTheResolvedDescription(): void
    {
        $stored = $this->keyLayout([self::KEY_ID => [self::LANGUAGE => self::STORED_DESCRIPTION]]);

        $this->assertSame(self::STORED_DESCRIPTION, $stored->getDescription());
        $this->assertTrue($stored->isDescriptionTranslated());

        $unlabelled = $this->keyLayout();

        $this->assertSame(
            self::OWN_DESCRIPTION,
            $unlabelled->getDescription(),
            "without a label row the key's own description column answers, as it always did"
        );
        $this->assertFalse($unlabelled->isDescriptionTranslated());
        $this->assertFalse($unlabelled->isTooltipTranslated());
    }

    /**
     * The composition reads nothing a layout response did not already hold: the key configuration
     * comes from the resolver the other key members are taken off, and both label walks are served
     * by the single preload the group endpoint issues. Measured as the calls the resolvers receive
     * for one key, which is what multiplies over a group.
     *
     * @throws Exception
     */
    public function testTheCompositionIssuesNoLookupOfItsOwnPerKey(): void
    {
        $relation = $this->relation(self::OWN_DESCRIPTION);
        $keyConfigReads = 0;
        $service = $this->service(
            $relation,
            null,
            self::OWN_DESCRIPTION,
            [],
            [],
            static function () use (&$keyConfigReads): void {
                ++$keyConfigReads;
            }
        );

        $this->labelResolverCalls = [];
        $definition = $service->getLayoutDefinition($relation, self::FIELD_NAME);

        $this->assertSame(1, $keyConfigReads, 'one key configuration read, which core serves from its runtime cache');
        $this->assertSame(
            ['resolveTitle', 'resolveDescription'],
            $this->calledMethods(),
            'two walks of the chain the preload already warmed, and no preload of its own'
        );

        // what the group endpoint does per key: the definition, then the labels published beside it
        $service->resolveKeyLabels($relation, $definition);

        $this->assertSame(2, $keyConfigReads, 'the second read is the same runtime cached row');
        $this->assertSame(
            ['resolveTitle', 'resolveDescription', 'resolveTitle', 'resolveDescription'],
            $this->calledMethods(),
            'four memo reads per key over a group, and still not one statement of its own'
        );
    }

    /**
     * @param array<int, array<string, string>> $labels
     * @param array<int, array<string, string>> $descriptions
     *
     * @throws Exception
     */
    private function keyLayout(array $descriptions = [], array $labels = []): KeyLayout
    {
        $relation = $this->relation(self::OWN_DESCRIPTION);

        return $this
            ->service($relation, null, self::OWN_DESCRIPTION, $labels, $descriptions)
            ->getKeyLayout(new LayoutParameter(self::FIELD_NAME), self::KEY_ID, self::GROUP_ID);
    }

    /**
     * The tooltip expression this path carried before the labels existed, kept here verbatim so the
     * promise above is checked against the old code rather than against a retyped expectation.
     */
    private function tooltipAsComposedBefore(string $definitionName, string $relationDescription): string
    {
        $fallbackTooltip = $definitionName;
        if (!empty($relationDescription)) {
            $fallbackTooltip .= ' - ' . $relationDescription;
        }

        return $fallbackTooltip;
    }

    /**
     * @param array<int, array<string, string>> $labels
     * @param array<int, array<string, string>> $descriptions
     *
     * @throws Exception
     */
    private function layoutDefinition(
        string $description,
        ?string $columnTitle,
        array $labels = [],
        array $descriptions = []
    ): Data {
        $relation = $this->relation($description);

        return $this
            ->service($relation, $columnTitle, $description, $labels, $descriptions)
            ->getLayoutDefinition($relation, self::FIELD_NAME);
    }

    /**
     * @param array<int, array<string, string>> $labels
     * @param array<int, array<string, string>> $descriptions
     *
     * @throws Exception
     */
    private function labelsOf(
        string $description,
        ?string $columnTitle,
        array $labels = [],
        array $descriptions = []
    ): KeyLabels {
        $relation = $this->relation($description);
        $service = $this->service($relation, $columnTitle, $description, $labels, $descriptions);
        $definition = $service->getLayoutDefinition($relation, self::FIELD_NAME);

        return $service->resolveKeyLabels($relation, $definition);
    }

    private function relation(string $description): KeyGroupRelation
    {
        $relation = new KeyGroupRelation();
        $relation->setKeyId(self::KEY_ID);
        $relation->setGroupId(self::GROUP_ID);
        $relation->setName(self::KEY_NAME);
        $relation->setDescription($description);
        $relation->setType('input');
        $relation->setDefinition(
            (string) json_encode(['fieldtype' => 'input', 'name' => self::KEY_NAME])
        );

        return $relation;
    }

    /**
     * @param array<int, array<string, string>> $labels
     * @param array<int, array<string, string>> $descriptions
     * @param callable():void|null $onKeyConfigRead
     *
     * @throws Exception
     */
    private function service(
        KeyGroupRelation $relation,
        ?string $columnTitle,
        string $description,
        array $labels = [],
        array $descriptions = [],
        ?callable $onKeyConfigRead = null,
        ?string $definitionTooltip = null
    ): KeyGroupLayoutService {
        // the key configuration carries the very description column the assignment reads through its
        // join, so the fixture mirrors the row the two are loaded from
        $keyConfig = $this->createKeyConfig(self::KEY_ID, self::KEY_NAME, $columnTitle);
        $keyConfig->setDescription($description === '' ? null : $description);

        $keyConfigResolver = $this->createMock(KeyConfigResolverInterface::class);
        $keyConfigResolver
            ->method('getById')
            ->willReturnCallback(static function (int $keyId) use ($keyConfig, $onKeyConfigRead): ?KeyConfig {
                if ($onKeyConfigRead !== null) {
                    $onKeyConfigRead();
                }

                return $keyId === self::KEY_ID ? $keyConfig : null;
            });

        $keyRelationResolver = $this->createMock(KeyRelationResolverInterface::class);
        $keyRelationResolver
            ->method('getByGroupAndKey')
            ->willReturn($relation);

        $serviceResolver = $definitionTooltip === null
            ? new MultiValueServiceResolver()
            : $this->serviceResolverCarryingATooltip($definitionTooltip);

        return new KeyGroupLayoutService(
            $serviceResolver,
            $keyRelationResolver,
            new ConcreteObjectResolver(),
            $keyConfigResolver,
            $this->createMock(DefinitionCacheResolverInterface::class),
            $this->createLabelResolver($labels, [], $descriptions),
            $this->createLabelLanguageResolver(self::LANGUAGE, self::DEFAULT_LANGUAGE),
            new InMemoryKeyLocalizationResolver(),
            new KeyQualifierResolver($serviceResolver),
            new ProvidedOptionNarrower(),
            $this->createOptionLabelLocalizer(),
            new NullLogger()
        );
    }

    /**
     * A key whose stored definition already declares a tooltip, which no layout path replaces.
     *
     * @throws Exception
     */
    private function serviceResolverCarryingATooltip(string $tooltip): ServiceResolverInterface
    {
        $serviceResolver = $this->createMock(ServiceResolverInterface::class);
        $serviceResolver
            ->method('getFieldDefinitionFromJson')
            ->willReturnCallback(static function (array $definition) use ($tooltip): Input {
                $input = new Input();
                $input->setName((string) ($definition['name'] ?? ''));
                $input->setTooltip($tooltip);

                return $input;
            });

        return $serviceResolver;
    }
}

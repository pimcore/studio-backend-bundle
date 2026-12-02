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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Service\OptionLabel;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\OptionLabel\OptionLabelStorage;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Tests\Unit\ClassificationStore\Repository\ListingDatabaseStubTrait;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use function array_map;
use function str_repeat;

/**
 * @internal
 */
final class OptionLabelStorageTest extends Unit
{
    use ListingDatabaseStubTrait;

    private const int KEY_ID = 42;

    private const string STEEL = 'stainless_steel';

    private const string LANGUAGE_DE = 'de';

    private const string LANGUAGE_OVERLENGTH = 'zh_Hant_TW_x_priv';

    public function testTheKeyIsReadInOneScopedStatementOrderedByOptionValueThenLanguage(): void
    {
        $this->stubDatabaseReturning([
            $this->createRow(self::STEEL, self::LANGUAGE_DE, 'Edelstahl'),
            $this->createRow(self::STEEL, 'en', 'Stainless steel'),
        ]);

        $optionLabels = (new OptionLabelStorage())->getByKey(self::KEY_ID);

        $query = $this->getExecutedQuery();
        $this->assertStringContainsString('`keyId` = :keyId', $query);
        $this->assertStringEndsWith(' ORDER BY `optionValue` ASC, `language` ASC', $query);

        $this->assertSame(
            [self::LANGUAGE_DE, 'en'],
            array_map(static fn (OptionLabel $label): string => $label->getLanguage(), $optionLabels)
        );
    }

    /**
     * A cleared column comes back cleared rather than as an empty string, so a caller cannot report
     * a translation the table does not carry.
     */
    public function testAClearedLabelIsReadBackAsAbsent(): void
    {
        $this->stubDatabaseReturning([$this->createRow(self::STEEL, self::LANGUAGE_DE, null)]);

        $optionLabel = (new OptionLabelStorage())->getByKey(self::KEY_ID)[0];

        $this->assertSame(self::STEEL, $optionLabel->getOptionValue());
        $this->assertNull($optionLabel->getLabel());
    }

    /**
     * Strict SQL mode is off in the default connection, so a locale too long for the column would
     * be written truncated and never found again under the real one. It is refused as a bad
     * argument rather than as a server error.
     */
    public function testALocaleTooLongForTheColumnIsRefusedRatherThanTruncated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new OptionLabelStorage())->remove(self::KEY_ID, self::STEEL, self::LANGUAGE_OVERLENGTH);
    }

    /**
     * The same rule on the other half of the address: a truncated option value would label an
     * option that does not exist.
     */
    public function testAnOptionValueTooLongForTheColumnIsRefusedRatherThanTruncated(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new OptionLabelStorage())->remove(self::KEY_ID, str_repeat('a', 256), self::LANGUAGE_DE);
    }

    /**
     * @return array<string, mixed>
     */
    private function createRow(string $optionValue, string $language, ?string $label): array
    {
        return [
            'keyId' => self::KEY_ID,
            'optionValue' => $optionValue,
            'language' => $language,
            'label' => $label,
        ];
    }
}

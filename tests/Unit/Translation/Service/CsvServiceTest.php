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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Translation\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolver;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\MappedParameter\CollectionFilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Hydrator\CsvSettingsHydratorInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Repository\TranslationRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\CsvService;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Model\Translation;
use Pimcore\Model\Translation\Listing;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Covers the League\Csv-based CSV generation. The relevant behaviour lives in the private
 * buildCsvContent(); it is exercised via reflection because export() only orchestrates
 * heavily-collaborating services around it.
 */
final class CsvServiceTest extends Unit
{
    private CsvService $csvService;

    public function _before(): void
    {
        $this->csvService = new CsvService(
            $this->makeEmpty(CsvSettingsHydratorInterface::class),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->makeEmpty(ServiceResolverInterface::class),
            $this->makeEmpty(TranslationRepositoryInterface::class),
            $this->makeEmpty(TranslatorServiceInterface::class),
        );
    }

    public function testHeaderAndBasicRow(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => 'Hello']],
            ['key', 'en']
        );

        $this->assertSame("key;en\r\ngreeting;Hello\r\n", $csv);
    }

    public function testLineBreaksArePreserved(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => "Hello\nWorld"]],
            ['key', 'en']
        );

        // Line break survives, wrapped in RFC 4180 quoting instead of being stripped to a space.
        $this->assertSame("key;en\r\ngreeting;\"Hello\nWorld\"\r\n", $csv);
    }

    public function testEmbeddedQuotesAreDoubled(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => 'say "hi"']],
            ['key', 'en']
        );

        $this->assertSame("key;en\r\ngreeting;\"say \"\"hi\"\"\"\r\n", $csv);
    }

    public function testBackslashBeforeQuoteIsDoubledNotEscaped(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => 'back\\"slash']],
            ['key', 'en']
        );

        // The backslash stays literal data and the quote is doubled. With League\Csv's default
        // escape character the quote would be left single, which standards-compliant readers
        // interpret as the end of the field.
        $this->assertSame("key;en\r\ngreeting;\"back\\\"\"slash\"\r\n", $csv);
    }

    public function testTrailingBackslashIsWrittenLiterally(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => 'trailing \\']],
            ['key', 'en']
        );

        // A value ending in a backslash produces a literal backslash before the closing enclosure.
        // This is valid RFC 4180; readers must not treat the backslash as an escape character.
        $this->assertSame("key;en\r\ngreeting;\"trailing \\\"\r\n", $csv);
    }

    public function testDelimiterInValueIsEnclosed(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'en' => 'a;b']],
            ['key', 'en']
        );

        $this->assertSame("key;en\r\ngreeting;\"a;b\"\r\n", $csv);
    }

    public function testMissingColumnRendersEmptyField(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting']],
            ['key', 'en']
        );

        $this->assertSame("key;en\r\ngreeting;\r\n", $csv);
    }

    public function testNonStringValuesAreCast(): void
    {
        $csv = $this->buildCsvContent(
            [['key' => 'greeting', 'creationDate' => 1714780800]],
            ['key', 'creationDate']
        );

        $this->assertSame("key;creationDate\r\ngreeting;1714780800\r\n", $csv);
    }

    public function testKeyAndValuesAreEscapedForFormulas(): void
    {
        $translation = new Translation();
        $translation->setKey('=HYPERLINK("http://example.invalid/x","k")');
        $translation->setCreationDate(1714780800);
        $translation->setModificationDate(1714780801);
        $translation->addTranslation('en', '+SUM(1)');
        $listing = $this->makeEmpty(Listing::class, ['getTranslations' => [$translation]]);

        $service = new CsvService(
            $this->makeEmpty(CsvSettingsHydratorInterface::class),
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(LanguageServiceInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class),
            new ServiceResolver(),
            $this->makeEmpty(TranslationRepositoryInterface::class),
            $this->makeEmpty(TranslatorServiceInterface::class, ['getTranslationList' => $listing]),
        );

        $method = new ReflectionMethod(CsvService::class, 'prepareTranslationData');
        $rows = $method->invoke(
            $service,
            'studio',
            $this->makeEmpty(CollectionFilterParameter::class),
            ['en']
        );

        $this->assertSame('\'=HYPERLINK("http://example.invalid/x","k")', $rows[0]['key']);
        $this->assertSame('\'+SUM(1)', $rows[0]['en']);
        $this->assertSame(1714780800, $rows[0]['creationDate']);
        $this->assertSame(1714780801, $rows[0]['modificationDate']);
    }

    private function buildCsvContent(array $translations, array $columns): string
    {
        $method = new ReflectionMethod(CsvService::class, 'buildCsvContent');

        return $method->invoke($this->csvService, $translations, $columns);
    }
}

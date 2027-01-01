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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\DataObject\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Service\LabelLanguageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\DataObject\Service\FieldTitleTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;
use function str_repeat;

/**
 * @internal
 */
final class FieldTitleTranslatorTest extends Unit
{
    public function testTheTitleIsTranslatedInTheStudioDomainForTheLabelLanguage(): void
    {
        $this->assertSame('studio|de|fieldTitle.Product.code', $this->createTranslator()->translate('fieldTitle.Product.code'));
    }

    public function testATitleThatCannotBeATranslationKeyIsReturnedAsItIs(): void
    {
        $title = str_repeat('a', 191);

        $this->assertSame($title, $this->createTranslator()->translate($title));
    }

    private function createTranslator(): FieldTitleTranslator
    {
        return new FieldTitleTranslator(
            $this->makeEmpty(LabelLanguageResolverInterface::class, ['getLabelLanguage' => 'de']),
            $this->makeEmpty(TranslatorInterface::class, [
                'trans' => static fn (string $id, array $parameters, ?string $domain, ?string $locale): string => $domain . '|' . $locale . '|' . $id,
            ]),
        );
    }
}

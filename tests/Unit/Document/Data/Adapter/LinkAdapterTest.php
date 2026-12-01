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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Data\Adapter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\LinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\Document\DocumentFieldKeys;
use Pimcore\Model\Document\Link;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
final class LinkAdapterTest extends Unit
{
    private const string URL = 'https://example.com/';

    private const string DIRECT = 'direct';

    private const string INTERNAL = 'internal';

    private const string DOCUMENT = 'document';

    private const string ASSET = 'asset';

    private const string LINK_TYPE = 'linkType';

    private const string INTERNAL_TYPE = 'internalType';

    private const array DIRECT_TARGET = [self::DIRECT, null, null, self::URL];

    private const array INTERNAL_TARGET = [self::INTERNAL, self::DOCUMENT, 5, ''];

    private const array ASSET_TARGET = [self::INTERNAL, self::ASSET, 6, ''];

    private const array OBJECT_TARGET = [self::INTERNAL, 'object', 7, ''];

    private const array NO_TARGET = [self::INTERNAL, null, null, ''];

    /**
     * @dataProvider settingsWithoutPathProvider
     */
    public function testSettingsWithoutPathKeepTheTarget(array $target, array $settings): void
    {
        $link = $this->createLink($target);

        $this->apply($link, $settings);

        $this->assertSame($target, $this->getTarget($link));
    }

    public static function settingsWithoutPathProvider(): array
    {
        // the settings as the document detail returns them: no `path`
        $readDirect = [
            self::INTERNAL => null,
            self::INTERNAL_TYPE => null,
            self::DIRECT => self::URL,
            self::LINK_TYPE => self::DIRECT,
            'href' => self::URL,
            'rawHref' => self::URL,
        ];
        $readInternal = [
            self::INTERNAL => 5,
            self::INTERNAL_TYPE => self::DOCUMENT,
            self::DIRECT => '',
            self::LINK_TYPE => self::INTERNAL,
            'href' => '/target',
            'rawHref' => '/target',
        ];
        $otherValues = [
            self::INTERNAL => null,
            self::INTERNAL_TYPE => self::ASSET,
            self::DIRECT => 'other',
            self::LINK_TYPE => self::DIRECT,
        ];

        return [
            'empty settings, direct link' => [self::DIRECT_TARGET, []],
            'empty settings, internal link' => [self::INTERNAL_TARGET, []],
            'empty settings, asset target' => [self::ASSET_TARGET, []],
            'empty settings, object target' => [self::OBJECT_TARGET, []],
            'settings as read, direct link' => [self::DIRECT_TARGET, $readDirect],
            'settings as read, internal link' => [self::INTERNAL_TARGET, $readInternal],
            'target fields alone, direct link' => [self::DIRECT_TARGET, $otherValues],
            'target fields alone, internal link' => [self::INTERNAL_TARGET, $otherValues],
            'target fields in another case' => [
                self::INTERNAL_TARGET,
                ['LinkType' => self::DIRECT, 'DIRECT' => 'other', 'internaltype' => self::ASSET, 'Internal' => null],
            ],
        ];
    }

    /**
     * @dataProvider emptyPathProvider
     */
    public function testEmptyPathClearsTheTarget(array $target, ?string $path): void
    {
        $link = $this->createLink($target);

        $this->apply($link, ['path' => $path]);

        $this->assertSame(self::NO_TARGET, $this->getTarget($link));
    }

    public static function emptyPathProvider(): array
    {
        return [
            'null, direct link' => [self::DIRECT_TARGET, null],
            'null, internal link' => [self::INTERNAL_TARGET, null],
            'empty string, direct link' => [self::DIRECT_TARGET, ''],
            'empty string, internal link' => [self::INTERNAL_TARGET, ''],
        ];
    }

    public function testPathSetsTheTarget(): void
    {
        $link = $this->createLink(self::INTERNAL_TARGET);

        $this->apply($link, [self::LINK_TYPE => self::DIRECT, 'path' => self::URL]);

        $this->assertSame(self::DIRECT, $link->getLinktype());
        $this->assertNull($link->getInternalType());
        $this->assertSame(self::URL, $link->getDirect());
    }

    /**
     * Written to the properties directly: setInternal() would load the target from the database.
     */
    private function createLink(array $target): Link
    {
        $link = new Link();
        [$linkType, $internalType, $internal, $direct] = $target;
        $link->setObjectVar('linktype', $linkType);
        $link->setObjectVar(self::INTERNAL_TYPE, $internalType);
        $link->setObjectVar(self::INTERNAL, $internal);
        $link->setObjectVar(self::DIRECT, $direct);

        return $link;
    }

    private function getTarget(Link $link): array
    {
        return [$link->getLinktype(), $link->getInternalType(), $link->getInternal(), $link->getDirect()];
    }

    private function apply(Link $link, array $settings): void
    {
        $adapter = new LinkAdapter(
            $this->makeEmpty(ServiceResolverInterface::class, ['getElementByPath' => null]),
            $this->makeEmpty(SecurityServiceInterface::class)
        );

        $adapter->setData(
            $link,
            [DocumentFieldKeys::SETTINGS_DATA->value => $settings],
            $this->makeEmpty(UserInterface::class)
        );
    }
}

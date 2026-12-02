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
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\ServiceResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\HardlinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\LinkAdapter;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\Adapter\PageAdapter;
use Pimcore\Bundle\StudioBackendBundle\Document\Data\SetterDataInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Document\StaticPageGenerator;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Hardlink;
use Pimcore\Model\Document\Link;
use Pimcore\Model\Document\Page;
use Pimcore\Model\UserInterface;

/**
 * Settings data is applied through setters, so only the settings of a document type may reach them.
 *
 * @internal
 */
final class SettingsDataFieldsTest extends Unit
{
    private const array NO_SETTINGS = [
        'id' => 42,
        'ID' => 42,
        'values' => ['id' => 42, 'key' => 'nested'],
        'published' => true,
        'userOwner' => 7,
        'locked' => 'self',
        'type' => 'folder',
        'index' => 9,
    ];

    public function testPageAppliesOnlyItsSettings(): void
    {
        // setTargetGroupIds() is added by the personalization bundle, whose settings are saved the same way.
        $page = new class() extends Page {
            public array $targetGroups = [];

            public function setTargetGroupIds(array $targetGroupIds): void
            {
                $this->targetGroups = $targetGroupIds;
            }
        };
        $this->initDocument($page);

        $adapter = new PageAdapter(
            $this->makeEmpty(SecurityServiceInterface::class),
            $this->createMock(StaticPageGenerator::class)
        );

        $this->apply($adapter, $page, [
            ...self::NO_SETTINGS,
            'controller' => 'App\\Controller\\PageController',
            'template' => 'page.html.twig',
            'title' => 'Title',
            'description' => 'Description',
            'prettyUrl' => '/pretty',
            'contentMainDocumentId' => null,
            'staticGeneratorEnabled' => true,
            'staticGeneratorLifetime' => 5,
            'targetGroupIds' => [3],
            // read-only values of the settings schema, sent back by the client as received
            'supportsContentMain' => true,
            'contentMainDocumentPath' => null,
            'url' => 'https://example.com/',
        ]);

        $this->assertDocumentIdentityUnchanged($page);
        $this->assertSame('App\\Controller\\PageController', $page->getObjectVar('controller'));
        $this->assertSame('page.html.twig', $page->getTemplate());
        $this->assertSame('Title', $page->getTitle());
        $this->assertSame('Description', $page->getDescription());
        $this->assertSame('/pretty', $page->getPrettyUrl());
        $this->assertTrue($page->getStaticGeneratorEnabled());
        $this->assertSame(5, $page->getStaticGeneratorLifetime());
        $this->assertSame([3], $page->targetGroups);
    }

    public function testEmailSettingsAreApplied(): void
    {
        $email = new Document\Email();
        $this->initDocument($email);

        $this->apply(
            new PageAdapter(
                $this->makeEmpty(SecurityServiceInterface::class),
                $this->createMock(StaticPageGenerator::class)
            ),
            $email,
            [
                ...self::NO_SETTINGS,
                'subject' => 's',
                'from' => 'f@example.com',
                'replyTo' => 'r@example.com',
                'to' => 't@example.com',
                'cc' => 'c@example.com',
                'bcc' => 'b@example.com',
            ]
        );

        $this->assertDocumentIdentityUnchanged($email);
        $this->assertSame(
            ['s', 'f@example.com', 'r@example.com', 't@example.com', 'c@example.com', 'b@example.com'],
            [
                $email->getSubject(),
                $email->getFrom(),
                $email->getReplyTo(),
                $email->getTo(),
                $email->getCc(),
                $email->getBcc(),
            ]
        );
    }

    public function testLinkAppliesOnlyItsSettings(): void
    {
        $link = new Link();
        $this->initDocument($link);

        $this->apply(
            new LinkAdapter(
                $this->makeEmpty(ServiceResolverInterface::class, ['getElementByPath' => null]),
                $this->makeEmpty(SecurityServiceInterface::class)
            ),
            $link,
            [...self::NO_SETTINGS, 'linkType' => 'direct', 'path' => 'https://example.com/']
        );

        $this->assertDocumentIdentityUnchanged($link);
        $this->assertSame('https://example.com/', $link->getDirect());
        $this->assertSame('direct', $link->getLinktype());
    }

    public function testHardlinkAppliesOnlyItsSettings(): void
    {
        $hardlink = new Hardlink();
        $this->initDocument($hardlink);
        $source = new Page();
        $source->setId(8);

        $this->apply(
            new HardlinkAdapter(
                $this->makeEmpty(DocumentResolverInterface::class, ['getByPath' => null, 'getById' => $source]),
                $this->makeEmpty(SecurityServiceInterface::class)
            ),
            $hardlink,
            [
                ...self::NO_SETTINGS,
                'sourceId' => 8,
                'propertiesFromSource' => true,
                'childrenFromSource' => true,
            ]
        );

        $this->assertDocumentIdentityUnchanged($hardlink);
        $this->assertSame(8, $hardlink->getSourceId());
        $this->assertTrue($hardlink->getPropertiesFromSource());
        $this->assertTrue($hardlink->getChildrenFromSource());
    }

    public function testOnlyBooleanPublishedValueCountsAsPublishing(): void
    {
        foreach (['false', 'yes', 1] as $value) {
            $this->assertFalse($this->applyPublishedToPage($value)->getMissingRequiredEditable());
        }

        $this->assertNull($this->applyPublishedToPage(true)->getMissingRequiredEditable());
    }

    private function applyPublishedToPage(mixed $published): Page
    {
        $page = new Page();
        $this->initDocument($page);

        $this->apply(
            new PageAdapter(
                $this->makeEmpty(SecurityServiceInterface::class),
                $this->createMock(StaticPageGenerator::class)
            ),
            $page,
            ['published' => $published]
        );

        return $page;
    }

    private function initDocument(Document $document): void
    {
        $document->setId(10);
        $document->setKey('own');
        $document->setPublished(false);
    }

    private function apply(SetterDataInterface $adapter, Document $document, array $settings): void
    {
        $adapter->setData($document, ['settingsData' => $settings], $this->makeEmpty(UserInterface::class));
    }

    private function assertDocumentIdentityUnchanged(Document $document): void
    {
        $this->assertSame(10, $document->getId());
        $this->assertSame('own', $document->getKey());
        $this->assertFalse($document->isPublished());
        $this->assertNull($document->getUserOwner());
        $this->assertNull($document->getLocked());
    }
}

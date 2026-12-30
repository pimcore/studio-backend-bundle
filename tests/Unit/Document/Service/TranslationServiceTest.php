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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Document\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\TranslationService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Page;
use Pimcore\Model\Document\Service as CoreDocumentService;
use Pimcore\Model\User;
use Pimcore\Model\UserInterface;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function in_array;

/**
 * @internal
 */
final class TranslationServiceTest extends Unit
{
    /**
     * Regression test: the foreach over the translation links must not overwrite the language
     * of the requested document (pimcore/platform-version#598).
     *
     * @throws Exception
     */
    public function testGetDocumentTranslationsReturnsLanguageOfRequestedDocument(): void
    {
        $document = $this->makeEmpty(Page::class, [
            'getId' => 2079,
            'getProperty' => 'en',
        ]);

        $service = $this->getTranslationService($document, ['en' => 2079, 'de' => 1835], viewable: [1835]);

        $translations = $service->getDocumentTranslations(2079);

        $this->assertSame('en', $translations->getLanguage());

        $links = $translations->getTranslationLinks();
        $this->assertCount(2, $links);
        $this->assertSame('en', $links[0]->getLanguage());
        $this->assertSame(2079, $links[0]->getDocumentId());
        $this->assertSame('de', $links[1]->getLanguage());
        $this->assertSame(1835, $links[1]->getDocumentId());
    }

    /**
     * Linked documents the user may not view (or that no longer exist) are left out of the list.
     *
     * @throws Exception
     */
    public function testGetDocumentTranslationsLeavesOutLinksTheUserCannotView(): void
    {
        $document = $this->makeEmpty(Page::class, [
            'getId' => 2079,
            'getProperty' => 'en',
        ]);

        $service = $this->getTranslationService(
            $document,
            ['en' => 2079, 'de' => 1835, 'fr' => 1900, 'it' => 1901],
            viewable: [1835],
            missing: [1901],
        );

        $links = $service->getDocumentTranslations(2079)->getTranslationLinks();

        $this->assertCount(2, $links);
        $this->assertSame('en', $links[0]->getLanguage());
        $this->assertSame(2079, $links[0]->getDocumentId());
        $this->assertSame('de', $links[1]->getLanguage());
        $this->assertSame(1835, $links[1]->getDocumentId());
    }

    /**
     * @throws Exception
     */
    public function testGetDocumentTranslationsWithoutLinksReturnsRequestedDocumentOnly(): void
    {
        $document = $this->makeEmpty(Page::class, [
            'getId' => 2079,
            'getProperty' => 'en',
        ]);

        $service = $this->getTranslationService($document, ['en' => 2079]);

        $this->assertCount(1, $service->getDocumentTranslations(2079)->getTranslationLinks());
    }

    /**
     * @throws Exception
     */
    public function testAddDocumentTranslationNamesTheLinkedSourceWhenViewable(): void
    {
        $service = $this->getTranslationService(
            $this->makeEmpty(Page::class, ['getId' => 2079, 'getProperty' => 'en']),
            [],
            viewable: [2080, 3000],
            translationSourceId: 3000,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Target Document is already linked to Source Document(ID: 3000). Please');

        $service->addDocumentTranslation(2079, 2080);
    }

    /**
     * @throws Exception
     */
    public function testAddDocumentTranslationHidesTheLinkedSourceWhenNotViewable(): void
    {
        $service = $this->getTranslationService(
            $this->makeEmpty(Page::class, ['getId' => 2079, 'getProperty' => 'en']),
            [],
            viewable: [2080],
            translationSourceId: 3000,
        );

        try {
            $service->addDocumentTranslation(2079, 2080);
            $this->fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('3000', $exception->getMessage());
            $this->assertSame(
                'Target Document is already linked to another document. Please unlink the existing relation first.',
                $exception->getMessage()
            );
        }
    }

    /**
     * @param array<string, int> $links
     * @param array<int, int> $viewable ids of linked documents the user may view
     * @param array<int, int> $missing ids of linked documents that do not exist
     *
     * @throws Exception
     */
    private function getTranslationService(
        Document $document,
        array $links,
        array $viewable = [],
        array $missing = [],
        int $translationSourceId = 0,
    ): TranslationService {
        $documentService = $this->makeEmpty(DocumentServiceInterface::class, [
            'getDocumentElement' => function (UserInterface $user, int $id) use ($document, $viewable, $missing) {
                if ($id === $document->getId()) {
                    return $document;
                }
                if (in_array($id, $missing, true)) {
                    throw new NotFoundException('document', $id);
                }
                if (!in_array($id, $viewable, true)) {
                    throw new ForbiddenException();
                }

                return $this->makeEmpty(Page::class, ['getId' => $id, 'getProperty' => 'de']);
            },
        ]);
        $service = new TranslationService(
            $documentService,
            $this->makeEmpty(EventDispatcherInterface::class),
            $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => new User()]),
        );

        // getTranslations() is a magic method (via the Dao) on the core service, so it cannot be stubbed directly
        $coreService = new class($links, $translationSourceId) extends CoreDocumentService {
            /**
             * @param array<string, int> $links
             */
            public function __construct(
                private readonly array $links,
                private readonly int $translationSourceId,
            ) {
            }

            public function getTranslations(Document $document, string $task = 'open'): array
            {
                return $this->links;
            }

            public function getTranslationSourceId(Document $document): int
            {
                return $this->translationSourceId;
            }
        };

        (new ReflectionProperty(TranslationService::class, 'coreDocumentService'))->setValue($service, $coreService);

        return $service;
    }
}

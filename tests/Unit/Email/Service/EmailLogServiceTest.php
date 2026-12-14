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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Email\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Repository\EmailLogRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\EmailLogService;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\MailServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Config;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Tool\Email\Log;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class EmailLogServiceTest extends Unit
{
    private const string SUBJECT = 'Subject {{ 7*7 }} end';

    protected function _before(): void
    {
        Config::setSystemConfiguration(['email' => []]);
    }

    protected function _after(): void
    {
        Config::setSystemConfiguration(null);
    }

    public function testDocumentEntrySubjectIsRenderedLiterally(): void
    {
        $entry = $this->createEntry(5, '<p>body</p>', false);
        $mail = $this->createService(true)->getEmailFromLogEntry($entry);

        $twig = new Environment(new ArrayLoader(), ['autoescape' => false]);
        $rendered = $twig->createTemplate($mail->getSubject() ?? '')->render($mail->getParams());

        $this->assertSame(self::SUBJECT, $rendered);
    }

    public function testLoggedParamsAreNotOverwrittenBySubjectHandling(): void
    {
        $entry = $this->createEntry(5, '<p>body</p>', false, [
            ['key' => 'studio_logged_subject', 'data' => ['type' => 'text', 'value' => 'original value']],
        ]);
        $mail = $this->createService(true)->getEmailFromLogEntry($entry);

        $this->assertSame('original value', $mail->getParams()['studio_logged_subject'] ?? null);

        $twig = new Environment(new ArrayLoader(), ['autoescape' => false]);
        $rendered = $twig->createTemplate($mail->getSubject() ?? '')->render($mail->getParams());
        $this->assertSame(self::SUBJECT, $rendered);
    }

    public function testEntryWithoutDocumentKeepsLoggedSubjectAndHtml(): void
    {
        $entry = $this->createEntry(null, '<p>body {{ 7*7 }}</p>', 'text');
        $mail = $this->createService(false)->getEmailFromLogEntry($entry);

        $this->assertSame(self::SUBJECT, $mail->getSubject());
        $this->assertSame('<p>body {{ 7*7 }}</p>', $mail->getHtmlBody());
    }

    public function testEntryWithoutDocumentFallsBackToText(): void
    {
        $entry = $this->createEntry(null, false, 'plain {{ 7*7 }}');
        $mail = $this->createService(false)->getEmailFromLogEntry($entry);

        $this->assertSame(self::SUBJECT, $mail->getSubject());
        $this->assertSame('plain {{ 7*7 }}', $mail->getTextBody());
    }

    public function testEntryWithoutDocumentKeepsBothHtmlAndTextBodies(): void
    {
        $entry = $this->createEntry(null, '<p>body</p>', 'plain body');
        $mail = $this->createService(false)->getEmailFromLogEntry($entry);

        $this->assertSame('<p>body</p>', $mail->getHtmlBody());
        $this->assertSame('plain body', $mail->getTextBody());
    }

    private function createEntry(?int $documentId, string|false $html, string|false $text, array $params = []): Log
    {
        $entry = $this->createMock(Log::class);
        $entry->method('getObjectVars')->willReturn(['subject' => self::SUBJECT]);
        $entry->method('getDocumentId')->willReturn($documentId);
        $entry->method('getHtmlLog')->willReturn($html);
        $entry->method('getTextLog')->willReturn($text);
        $entry->method('getParams')->willReturn($params);

        return $entry;
    }

    private function createService(bool $withDocument): EmailLogService
    {
        $documents = $this->createMock(DocumentResolverInterface::class);
        if ($withDocument) {
            $documents->method('getById')->willReturn($this->createMock(Email::class));
        }

        return new EmailLogService(
            $documents,
            $this->createMock(EmailLogRepositoryInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(MailServiceInterface::class),
            $this->createMock(TranslatorServiceInterface::class),
        );
    }

    public function testGetEntryParamsNormalizesNonStringValues(): void
    {
        $emailLog = $this->makeEmpty(Log::class, [
            'getParams' => [
                ['key' => 'bool', 'data' => ['type' => 'bool', 'value' => true]],
                ['key' => 'int', 'data' => ['type' => 'int', 'value' => 118]],
                ['key' => 'array', 'data' => ['type' => 'array', 'value' => ['foo' => 'bar']]],
            ],
        ]);
        $repository = $this->makeEmpty(EmailLogRepositoryInterface::class, [
            'getExistingEntry' => $emailLog,
        ]);
        $eventDispatcher = $this->makeEmpty(EventDispatcherInterface::class, [
            'dispatch' => static fn (object $event): object => $event,
        ]);
        $service = new EmailLogService(
            $this->makeEmpty(DocumentResolverInterface::class),
            $repository,
            $eventDispatcher,
            $this->makeEmpty(MailServiceInterface::class),
            $this->makeEmpty(TranslatorServiceInterface::class),
        );

        $params = $service->getEntryParams(1);

        $this->assertSame('true', $params[0]->getValue());
        $this->assertSame('118', $params[1]->getValue());
        $this->assertSame('{"foo":"bar"}', $params[2]->getValue());
    }
}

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
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\EmailAddressParameter;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\EmailLogServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\EmailSendService;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\MailServiceInterface;
use Pimcore\Mail;
use Pimcore\Model\Tool\Email\Log;

/**
 * @internal
 */
final class EmailSendServiceTest extends Unit
{
    public function testResendWithoutDocumentSendsWithoutRendering(): void
    {
        $mail = $this->createMock(Mail::class);
        $mail->expects($this->once())->method('sendWithoutRendering');
        $mail->expects($this->never())->method('send');
        $mail->expects($this->once())->method('disableLogging');

        $this->createService($mail, null)->resendEmail(1);
    }

    public function testForwardWithoutDocumentSendsWithoutRendering(): void
    {
        $mail = $this->createMock(Mail::class);
        $mail->expects($this->once())->method('sendWithoutRendering');
        $mail->expects($this->never())->method('send');

        $this->createService($mail, null)->forwardEmail(1, new EmailAddressParameter('new@example.com'));
    }

    public function testResendWithDocumentStillRenders(): void
    {
        $mail = $this->createMock(Mail::class);
        $mail->expects($this->once())->method('send');
        $mail->expects($this->never())->method('sendWithoutRendering');

        $this->createService($mail, 5)->resendEmail(1);
    }

    public function testForwardWithDocumentStillRenders(): void
    {
        $mail = $this->createMock(Mail::class);
        $mail->expects($this->once())->method('send');
        $mail->expects($this->never())->method('sendWithoutRendering');

        $this->createService($mail, 5)->forwardEmail(1, new EmailAddressParameter('new@example.com'));
    }

    private function createService(Mail $mail, ?int $documentId): EmailSendService
    {
        $entry = $this->createMock(Log::class);
        $entry->method('getDocumentId')->willReturn($documentId);

        $logService = $this->createMock(EmailLogServiceInterface::class);
        $logService->method('getEntry')->willReturn($entry);
        $logService->method('getEmailFromLogEntry')->willReturn($mail);

        return new EmailSendService(
            $this->createMock(DocumentResolverInterface::class),
            $logService,
            $this->createMock(MailServiceInterface::class),
        );
    }
}

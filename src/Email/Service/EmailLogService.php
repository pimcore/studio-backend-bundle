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

namespace Pimcore\Bundle\StudioBackendBundle\Email\Service;

use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Event\PreResponse\EmailLogEntryDetailEvent;
use Pimcore\Bundle\StudioBackendBundle\Email\Event\PreResponse\EmailLogEntryEvent;
use Pimcore\Bundle\StudioBackendBundle\Email\Event\PreResponse\EmailLogEntryParamsEvent;
use Pimcore\Bundle\StudioBackendBundle\Email\MappedParameter\EmailLogParameters;
use Pimcore\Bundle\StudioBackendBundle\Email\Repository\EmailLogRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\EmailLogEntry;
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\EmailLogEntryDetail;
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\EmailLogEntryParameter;
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\ObjectParameter;
use Pimcore\Bundle\StudioBackendBundle\Email\Util\Trait\EmailLogFieldTrait;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\EnvironmentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\TranslatorServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\ElementTypes;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\DatabaseErrorTrait;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\ElementProviderTrait;
use Pimcore\Mail;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Tool\Email\Log;
use Pimcore\Twig\Extension\Templating\Placeholder\Exception;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use function array_key_exists;
use function count;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function sprintf;

/**
 * @internal
 */
final readonly class EmailLogService implements EmailLogServiceInterface
{
    use DatabaseErrorTrait;
    use ElementProviderTrait;
    use EmailLogFieldTrait;

    private const string CHILDREN_PARAMS_KEY = 'children';

    private const string LOGGED_SUBJECT_PARAM = 'studio_logged_subject';

    public function __construct(
        private DocumentResolverInterface $documentResolver,
        private EmailLogRepositoryInterface $emailLogRepository,
        private EventDispatcherInterface $eventDispatcher,
        private MailServiceInterface $mailService,
        private TranslatorServiceInterface $translatorService,
    ) {
    }

    public function listEntries(EmailLogParameters $parameters): Collection
    {
        $list = [];
        $listing = $this->emailLogRepository->getListing($parameters);
        foreach ($listing as $listEntry) {
            $entry = new EmailLogEntry(
                $listEntry->getId(),
                $listEntry->getSentDate(),
                $listEntry->getEmailLogExistsHtml() === 1,
                $listEntry->getEmailLogExistsText() === 1,
                (bool) $listEntry->getError(),
                $this->sanitizeEmailAddress($this->getFromAddress($listEntry)),
                $this->sanitizeEmailAddress($listEntry->getTo()),
                $this->getSubjectLine($listEntry),
            );

            $this->eventDispatcher->dispatch(
                new EmailLogEntryEvent($entry),
                EmailLogEntryEvent::EVENT_NAME
            );

            $list[] = $entry;
        }

        return new Collection(
            $listing->getTotalCount(),
            $list
        );
    }

    /**
     * @throws NotFoundException
     */
    public function getEntry(int $id): Log
    {
        return $this->emailLogRepository->getExistingEntry($id);
    }

    /**
     * @throws NotFoundException
     */
    public function getEntryDetails(int $id): EmailLogEntryDetail
    {
        $entry = $this->getEntry($id);
        $error = $entry->getError();
        $emailLogEntry = new EmailLogEntryDetail(
            $entry->getId(),
            $entry->getSentDate(),
            $entry->getEmailLogExistsHtml() === 1,
            $entry->getEmailLogExistsText() === 1,
            (bool)$error,
            $this->sanitizeEmailAddress($this->getFromAddress($entry)),
            $this->sanitizeEmailAddress($entry->getTo()),
            $this->getSubjectLine($entry),
            $entry->getBcc(),
            $entry->getCc(),
            $error
        );

        $this->eventDispatcher->dispatch(
            new EmailLogEntryDetailEvent($emailLogEntry),
            EmailLogEntryDetailEvent::EVENT_NAME
        );

        return $emailLogEntry;
    }

    /**
     * @throws NotFoundException
     */
    public function getEntryText(int $id): string
    {
        $text = $this->getEntry($id)->getTextLog();
        if ($text === false) {
            throw new NotFoundException('email text', $id);
        }

        return $text;
    }

    /**
     * @throws NotFoundException
     */
    public function getEntryHtml(int $id): string
    {
        $html = $this->getEntry($id)->getHtmlLog();
        if ($html === false) {
            throw new NotFoundException('email html', $id);
        }

        return $html;
    }

    /**
     * @throws NotFoundException
     *
     * @return EmailLogEntryParameter[]
     */
    public function getEntryParams(int $id): array
    {
        $params = $this->getEntry($id)->getParams();
        $parsedParams = [];

        foreach ($params as $entry) {
            $value = isset($entry[self::CHILDREN_PARAMS_KEY]) && is_array($entry[self::CHILDREN_PARAMS_KEY])
                ? $this->translatorService->translate(
                    'studio_email_param_children',
                    ['%count%' => count($entry[self::CHILDREN_PARAMS_KEY])]
                )
                : $this->parseParamValueFromLog($entry);

            if ($value instanceof ElementInterface) {
                $parsedParams[] = $this->handleObjectParam($value, $entry['key']);

                continue;
            }

            $parsedParam = new EmailLogEntryParameter(
                $entry['key'],
                $this->normalizeParamValue($value)
            );

            $this->eventDispatcher->dispatch(
                new EmailLogEntryParamsEvent($parsedParam),
                EmailLogEntryParamsEvent::EVENT_NAME
            );
            $parsedParams[] = $parsedParam;
        }

        return $parsedParams;
    }

    /**
     * @throws NotFoundException
     */
    public function deleteEntry(int $id): void
    {
        $this->emailLogRepository->deleteEntry($id);
    }

    /**
     * @throws EnvironmentException
     * @throws InvalidElementTypeException
     * @throws NotFoundException
     */
    public function getEmailFromLogEntry(Log $emailLogEntry): Mail
    {
        $mail = new Mail();
        $mail->subject($this->getSubjectLine($emailLogEntry) ?? '');
        $this->mailService->setMailFromAddress($this->getFromAddress($emailLogEntry) ?? '', $mail);
        $this->setEmailContentFromLog($emailLogEntry, $mail);
        $this->setLiteralSubjectForDocumentEntry($emailLogEntry, $mail);
        $mail->preventDebugInformationAppending();
        $mail->setIgnoreDebugMode(true);

        return $mail;
    }

    /**
     * Document-based entries are rendered again on send. The logged subject is already final text,
     * so it is passed as a parameter and the subject template only prints that parameter.
     */
    private function setLiteralSubjectForDocumentEntry(Log $emailLogEntry, Mail $mail): void
    {
        $subject = $mail->getSubject();
        if ($emailLogEntry->getDocumentId() === null || $subject === null || $subject === '') {
            return;
        }

        $paramName = self::LOGGED_SUBJECT_PARAM;
        while (array_key_exists($paramName, $mail->getParams())) {
            $paramName .= '_';
        }

        $mail->setParam($paramName, $subject);
        $mail->subject('{{ ' . $paramName . ' }}');
    }

    /**
     * @throws EnvironmentException
     * @throws InvalidElementTypeException
     * @throws NotFoundException
     */
    private function setEmailContentFromLog(Log $emailLogEntry, Mail $mail): void
    {
        $documentId = $emailLogEntry->getDocumentId();
        if ($documentId !== null) {
            $this->setEmailDocumentContent($documentId, $emailLogEntry, $mail);

            return;
        }

        $htmlLog = $emailLogEntry->getHtmlLog();
        if ($htmlLog) {
            $mail->html($htmlLog);
        }

        $textLog = $emailLogEntry->getTextLog();
        if ($textLog) {
            $mail->text($textLog);
        }
    }

    /**
     * @throws EnvironmentException
     * @throws InvalidElementTypeException
     * @throws NotFoundException
     */
    private function setEmailDocumentContent(int $documentId, Log $emailLogEntry, Mail $mail): void
    {
        $document = $this->documentResolver->getById($documentId);
        if (!$document) {
            throw new NotFoundException('email document', $documentId);
        }
        $this->mailService->setMailDocumentContent($document, $mail);

        try {
            $params = $emailLogEntry->getParams();
            foreach ($params as $entry) {
                $value = isset($entry[self::CHILDREN_PARAMS_KEY]) && is_array($entry[self::CHILDREN_PARAMS_KEY])
                    ? array_column(
                        array_map([$this, 'parseParamValueFromLog'], $entry[self::CHILDREN_PARAMS_KEY]),
                        null,
                        'key'
                    )
                    : $this->parseParamValueFromLog($entry);

                $mail->setParam($entry['key'], $value);
            }
        } catch (Exception $exception) {
            throw new EnvironmentException(
                sprintf(
                    'Failed to get email document params: %s',
                    $exception->getMessage()
                ),
                previous: $this->databaseCause($exception)
            );
        }
    }

    private function parseParamValueFromLog(array $parameter): mixed
    {
        $data = $parameter['data'];
        if ($data['type'] !== ElementTypes::TYPE_OBJECT || !isset($data['objectClass'])) {
            return $data['value'];
        }

        $class = '\\' . ltrim($data['objectClass'], '\\');
        if (!empty($data['objectId']) && is_subclass_of($class, ElementInterface::class)) {
            $obj = $class::getById($data['objectId']);
            if ($obj !== null) {
                return $obj;
            }
        }

        return null;
    }

    private function normalizeParamValue(mixed $value): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode(
            $value,
            JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        return $encoded === false ? null : $encoded;
    }

    private function handleObjectParam(ElementInterface $object, string $name): EmailLogEntryParameter
    {
        $path = $object->getRealFullPath();
        $parsedParam = new EmailLogEntryParameter(
            $name,
            $path,
            new ObjectParameter(
                $object->getId(),
                $this->getElementType($object),
                $object->getType(),
                $object::class,
                $path,
            )
        );

        $this->eventDispatcher->dispatch(
            new EmailLogEntryParamsEvent($parsedParam),
            EmailLogEntryParamsEvent::EVENT_NAME
        );

        return $parsedParam;
    }

    private function sanitizeEmailAddress(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $pattern = '/"([^"]+)" <([^>]+)>/';
        $replacement = '$1 ($2)';

        return preg_replace($pattern, $replacement, $email);
    }
}

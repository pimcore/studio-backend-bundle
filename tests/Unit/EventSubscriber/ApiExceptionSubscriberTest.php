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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\EventSubscriber;

use Codeception\Test\Unit;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Exception;
use OpenApi\Attributes\Schema;
use PDOException;
use Pimcore\Bundle\StudioBackendBundle\Element\Hydrator\ValidationErrorHydrator;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ValidationError;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ValidationErrorPath;
use Pimcore\Bundle\StudioBackendBundle\Element\Schema\ValidationFailedError;
use Pimcore\Bundle\StudioBackendBundle\EventSubscriber\ApiExceptionSubscriber;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\DatabaseException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementPublishingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\FieldValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\RateLimitException;
use Pimcore\Model\Element\StructuredValidationException;
use Pimcore\Model\Element\ValidationMessageKey;
use Pimcore\Model\Element\ValidationPathSegment;
use ReflectionClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Throwable;

/**
 * @internal
 */
final class ApiExceptionSubscriberTest extends Unit
{
    private const string URL_PREFIX = '/pimcore-studio/api';

    private const string MCP_PATH = '/pimcore-mcp/agent/documents';

    private const string OBJECT_PATH = '/pimcore-studio/api/data-objects/1';

    private const string DATABASE_MESSAGE = 'Database error, see logs for details';

    private const string DRIVER_TEXT = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded';

    public function testStudioPathExceptionIsConvertedToTheJsonEnvelope(): void
    {
        $event = $this->createEvent('/pimcore-studio/api/assets/1', new NotFoundHttpException('gone'));

        $this->createSubscriber()->onKernelException($event);

        $this->assertNotNull($event->getResponse());
        $this->assertSame(404, $event->getResponse()->getStatusCode());
    }

    public function testInvalidArgumentOnAStudioPathIsAnsweredAsUnprocessable(): void
    {
        $event = $this->createEvent(
            '/pimcore-studio/api/assets',
            new InvalidArgumentException('Date metadata must be a timestamp')
        );

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string)$response->getContent(), true);
        $this->assertSame('Date metadata must be a timestamp', $payload['message']);
    }

    public function testARefusedWriteToAReadOnlyConfigurationIsAnsweredAsUnprocessable(): void
    {
        $event = $this->createEvent(
            '/pimcore-studio/api/perspectives/configuration/studio_default_perspective',
            new NotWriteableException('perspective', 'Perspective configuration (studio_default_perspective) is not writeable.')
        );

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            [
                'message' => 'Perspective configuration (studio_default_perspective) is not writeable.',
                'errorKey' => 'error_something_generic_went_wrong',
            ],
            json_decode((string)$response->getContent(), true)
        );
    }

    /**
     * The rate limiter now covers MCP paths, so its 429 has to reach the same envelope
     * every other Studio error uses rather than Symfony's default error rendering.
     */
    public function testMcpRateLimitExceptionIsConvertedToTheJsonEnvelope(): void
    {
        $event = $this->createEvent(self::MCP_PATH, new RateLimitException());

        $this->createSubscriber()->onKernelException($event);

        $this->assertNotNull($event->getResponse());
        $this->assertSame(429, $event->getResponse()->getStatusCode());
    }

    /**
     * MCP is JSON-RPC and owns its own error shapes. Only the exception this bundle raises
     * there is claimed; anything the MCP server itself produces must pass through untouched.
     */
    public function testOtherMcpExceptionsArePassedThrough(): void
    {
        $event = $this->createEvent(self::MCP_PATH, new NotFoundHttpException('unknown tool group'));

        $this->createSubscriber()->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    /**
     * The OAuth registration endpoint is outside the Studio API prefix, so before the
     * limiter covered it this exception fell through to Symfony's default error renderer:
     * the status was right, the body was an HTML error page, and in dev a stack trace on a
     * public unauthenticated endpoint. RFC 7591 clients parse JSON.
     */
    public function testOAuthRegisterRateLimitExceptionIsConvertedToTheJsonEnvelope(): void
    {
        $event = $this->createEvent('/pimcore-oauth/register', new RateLimitException());

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        $this->assertSame(
            'application/json',
            explode(';', (string) $response->headers->get('Content-Type'))[0],
        );

        $body = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('message', $body);
        $this->assertSame('Rate limit exceeded. Please try again later.', $body['message']);
    }

    /**
     * Encoded the way the rate limiter matches it, so the two agree on what counts as the
     * registration endpoint.
     */
    public function testEncodedOAuthRegisterPathIsAlsoConverted(): void
    {
        $event = $this->createEvent('/pimcore-oauth/%72egister', new RateLimitException());

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
    }

    /**
     * A foreign exception outside the Studio API still belongs to whoever serves that
     * path. Only this bundle's own RateLimitException is claimed everywhere, because only
     * this bundle raises it.
     */
    /**
     * A request DTO mapped with allow_extra_attributes false refuses keys it does not
     * declare. The serializer reports that with a non-HTTP exception, which would end as a
     * 500; it is the client's mistake, so it becomes a 422 that names the keys.
     */
    public function testUnknownRequestFieldsAreRefusedAsUnprocessable(): void
    {
        $event = $this->createEvent(
            '/pimcore-studio/api/service-user/42',
            new ExtraAttributesException(['active', 'permission'])
        );

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame('The request contains unsupported fields: active, permission.', $body['message']);
    }

    public function testUnknownRequestFieldsOutsideTheStudioApiAreIgnored(): void
    {
        $event = $this->createEvent('/somewhere-else', new ExtraAttributesException(['active']));

        $this->createSubscriber()->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    public function testForeignExceptionOnANonStudioPathIsIgnored(): void
    {
        $event = $this->createEvent('/some/other/path', new NotFoundHttpException('not ours'));

        $this->createSubscriber()->onKernelException($event);

        $this->assertNull($event->getResponse());
    }

    public function testFieldValidationFailureCarriesTheValidationErrors(): void
    {
        $leaf = (new StructuredValidationException('Empty mandatory field [ name ]'))
            ->setTranslation(ValidationMessageKey::MANDATORY)
            ->setField('name', 'Name')
            ->addPathSegment(new ValidationPathSegment(field: 'localizedfields', language: 'en'));
        $exception = new FieldValidationFailedException('Validation failed: Empty mandatory field', previous: $leaf);
        $event = $this->createEvent('/pimcore-studio/api/data-objects/1', $exception);

        $this->createSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertSame(422, $response->getStatusCode());
        $raw = $response->getContent();
        $this->assertStringContainsString('"parameters":{}', $raw);
        $data = json_decode($raw, true);
        $this->assertSame('Validation failed: Empty mandatory field', $data['message']);
        $this->assertSame('error_element_validation_failed', $data['errorKey']);
        $this->assertSame(
            [
                'field' => 'name',
                'fieldTitle' => 'Name',
                'path' => [
                    [
                        'field' => 'localizedfields',
                        'title' => null,
                        'language' => 'en',
                        'index' => null,
                        'type' => null,
                        'typeTitle' => null,
                    ],
                ],
                'message' => 'Empty mandatory field [ name ]',
                'messageKey' => 'validation.mandatory',
                'parameters' => [],
            ],
            $data['validationErrors'][0]
        );
    }

    public function testEmptyMessageStillReturnsTheValidationErrors(): void
    {
        $leaf = (new StructuredValidationException('Leaf'))->setTranslation(ValidationMessageKey::MANDATORY)->setField('name');
        $exception = new FieldValidationFailedException('', previous: $leaf);
        $event = $this->createEvent('/pimcore-studio/api/data-objects/1', $exception);

        $this->createSubscriber()->onKernelException($event);

        $data = json_decode($event->getResponse()->getContent(), true);
        $this->assertSame('', $data['message']);
        $this->assertSame('name', $data['validationErrors'][0]['field']);
    }

    public function testValueOfALanguageTheUserCannotViewIsNotReturned(): void
    {
        $leaf = (new StructuredValidationException("Invalid option 'not-an-email' for field [ mail ]"))
            ->setTranslation(ValidationMessageKey::INVALID_EMAIL, ['value' => 'not-an-email'])
            ->setField('mail')
            ->addPathSegment(new ValidationPathSegment(field: 'localizedfields', language: 'en'));
        $exception = new FieldValidationFailedException(
            "Invalid option 'not-an-email' for field [ mail ]",
            previous: $leaf,
            viewableLanguages: ['de']
        );
        $event = $this->createEvent('/pimcore-studio/api/data-objects/1', $exception);

        $this->createSubscriber()->onKernelException($event);

        $raw = $event->getResponse()->getContent();
        $this->assertStringContainsString('"parameters":{}', $raw);
        $this->assertStringNotContainsString('not-an-email', $raw);
        $this->assertSame('Validation failed', json_decode($raw, true)['message']);
    }

    public function testPayloadMatchesTheDocumentedSchema(): void
    {
        $leaf = (new StructuredValidationException('Empty mandatory field [ name ]'))
            ->setTranslation(ValidationMessageKey::MANDATORY)
            ->setField('name')
            ->addPathSegment(new ValidationPathSegment(field: 'localizedfields', language: 'en'));
        $event = $this->createEvent(
            '/pimcore-studio/api/data-objects/1',
            new FieldValidationFailedException('Validation failed', previous: $leaf)
        );

        $this->createSubscriber()->onKernelException($event);

        $data = json_decode($event->getResponse()->getContent(), true);
        $this->assertSame([], array_diff($this->requiredKeys(ValidationFailedError::class), array_keys($data)));
        $this->assertEqualsCanonicalizing(
            $this->requiredKeys(ValidationError::class),
            array_keys($data['validationErrors'][0])
        );
        $this->assertEqualsCanonicalizing(
            $this->requiredKeys(ValidationErrorPath::class),
            array_keys($data['validationErrors'][0]['path'][0])
        );
    }

    public function testUnprocessableRequestWithoutErrorKeyStillMatchesTheDocumentedSchema(): void
    {
        $event = $this->createEvent(
            '/pimcore-studio/api/assets/1',
            new UnprocessableEntityHttpException('Unreadable body')
        );

        $this->createSubscriber()->onKernelException($event);

        $data = json_decode($event->getResponse()->getContent(), true);
        $this->assertSame(422, $event->getResponse()->getStatusCode());
        $this->assertSame([], array_diff($this->requiredKeys(ValidationFailedError::class), array_keys($data)));
        $this->assertArrayNotHasKey('errorKey', $data);
    }

    public function testFieldValidationFailureWithoutElementExceptionKeepsTheLegacyShape(): void
    {
        $event = $this->createEvent(
            '/pimcore-studio/api/data-objects/1',
            new FieldValidationFailedException('Something failed')
        );

        $this->createSubscriber()->onKernelException($event);

        $this->assertSame(
            ['message' => 'Something failed', 'errorKey' => 'error_element_validation_failed'],
            json_decode($event->getResponse()->getContent(), true)
        );
    }

    public function testDatabaseErrorTextIsReplacedByAGenericMessage(): void
    {
        $cause = $this->createDatabaseError();
        $data = $this->answer(new ElementSavingFailedException(1, $cause->getMessage(), $cause));

        $this->assertSame(
            ['message' => self::DATABASE_MESSAGE, 'errorKey' => 'error_something_generic_went_wrong'],
            $data
        );
    }

    public function testDevEnvironmentKeepsTheDatabaseErrorTextInTheDetail(): void
    {
        $cause = $this->createDatabaseError();
        $exception = new ElementSavingFailedException(1, $cause->getMessage(), $cause);

        $data = $this->answer($exception, 'dev');

        $this->assertSame(self::DATABASE_MESSAGE, $data['message']);
        $this->assertStringStartsWith($exception->getMessage() . "\n#0 ", $data['detail']);
    }

    public function testDatabaseErrorBehindAnotherApiExceptionIsReplaced(): void
    {
        $cause = $this->createDatabaseError();
        $inner = new DatabaseException($cause->getMessage(), $cause);

        $data = $this->answer(new ElementSavingFailedException(1, $inner->getMessage(), $inner));

        $this->assertSame(self::DATABASE_MESSAGE, $data['message']);
    }

    public function testPlainPdoErrorTextIsReplaced(): void
    {
        $cause = new PDOException(self::DRIVER_TEXT);

        $data = $this->answer(new DatabaseException('Could not save user: ' . $cause->getMessage(), $cause));

        $this->assertSame(self::DATABASE_MESSAGE, $data['message']);
    }

    public function testDriverErrorTextIsReplaced(): void
    {
        $cause = PdoDriverException::new(new PDOException(self::DRIVER_TEXT));

        $data = $this->answer(new DatabaseException($cause->getMessage(), $cause));

        $this->assertSame(self::DATABASE_MESSAGE, $data['message']);
    }

    public function testMessageWithoutTheDatabaseErrorTextIsKept(): void
    {
        $data = $this->answer(
            new DatabaseException('The service user could not be saved.', $this->createDatabaseError())
        );

        $this->assertSame('The service user could not be saved.', $data['message']);
    }

    public function testListenerExceptionTextIsKept(): void
    {
        $cause = new Exception('SKU must be unique', previous: $this->createDatabaseError());

        $data = $this->answer(new ElementSavingFailedException(1, $cause->getMessage(), $cause), 'dev');

        $this->assertSame('Failed to save element with ID 1: SKU must be unique', $data['message']);
        $this->assertStringStartsWith('#0 ', $data['detail']);
    }

    public function testOtherApiExceptionIsUnchanged(): void
    {
        $data = $this->answer(new ElementSavingFailedException(1, 'Disk is full'));

        $this->assertSame(
            [
                'message' => 'Failed to save element with ID 1: Disk is full',
                'errorKey' => 'error_something_generic_went_wrong',
            ],
            $data
        );
    }

    public function testDatabaseErrorWithoutTextLeavesTheMessageAlone(): void
    {
        $data = $this->answer(new ElementSavingFailedException(1, 'Disk is full', new PDOException()));

        $this->assertSame('Failed to save element with ID 1: Disk is full', $data['message']);
    }

    public function testDatabaseErrorTextOfAPlainHttpExceptionIsReplacedWithoutErrorKey(): void
    {
        $cause = $this->createDatabaseError();

        $data = $this->answer(new HttpException(500, $cause->getMessage(), $cause));

        $this->assertSame(['message' => self::DATABASE_MESSAGE], $data);
    }

    public function testReplacedDatabaseErrorTextKeepsTheStatusOfTheException(): void
    {
        $cause = $this->createDatabaseError();

        $data = $this->answer(new ElementPublishingFailedException(1, $cause->getMessage(), $cause), status: 400);

        $this->assertSame(self::DATABASE_MESSAGE, $data['message']);
    }

    /**
     * @return list<string>
     */
    private function requiredKeys(string $schemaClass): array
    {
        $schema = (new ReflectionClass($schemaClass))->getAttributes(Schema::class)[0]->newInstance();

        return $schema->required;
    }

    private function createDatabaseError(): LockWaitTimeoutException
    {
        return new LockWaitTimeoutException(PdoDriverException::new(new PDOException(self::DRIVER_TEXT)), null);
    }

    private function answer(Throwable $exception, string $environment = 'prod', int $status = 500): array
    {
        $event = $this->createEvent(self::OBJECT_PATH, $exception);

        $this->createSubscriber($environment)->onKernelException($event);

        $response = $event->getResponse();
        $this->assertNotNull($response);
        $this->assertSame($status, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true);
    }

    private function createSubscriber(string $environment = 'prod'): ApiExceptionSubscriber
    {
        return new ApiExceptionSubscriber($environment, self::URL_PREFIX, new ValidationErrorHydrator());
    }

    private function createEvent(string $path, Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createKernelStub(),
            Request::create($path, 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception
        );
    }

    private function createKernelStub(): HttpKernelInterface
    {
        return new class() implements HttpKernelInterface {
            public function handle(
                Request $request,
                int $type = self::MAIN_REQUEST,
                bool $catch = true
            ): Response {
                return new Response();
            }
        };
    }
}

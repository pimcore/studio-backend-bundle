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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\User\MappedParameter;

use Codeception\Test\Unit;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\UpdateUserParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Schema\UpdateUserProfile;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * The request bodies of the profile and user update take an optional "oldPassword".
 *
 * @internal
 */
final class OldPasswordPayloadTest extends Unit
{
    private const array PROFILE = [
        'firstname' => 'Test',
        'lastname' => 'User',
        'email' => 'test@example.com',
        'language' => 'en',
        'dateTimeLocale' => null,
        'welcomeScreen' => false,
        'memorizeTabs' => false,
        'contentLanguages' => [],
        'keyBindings' => [],
    ];

    private const array USER = self::PROFILE + [
        'active' => true,
        'admin' => false,
        'classes' => [],
        'docTypes' => [],
        'closeWarning' => false,
        'allowDirtyClose' => false,
        'parentId' => 0,
        'permissions' => [],
        'roles' => [],
        'twoFactorAuthenticationRequired' => false,
        'websiteTranslationLanguagesEdit' => [],
        'websiteTranslationLanguagesView' => [],
        'assetWorkspaces' => [],
        'dataObjectWorkspaces' => [],
        'documentWorkspaces' => [],
    ];

    /**
     * @dataProvider payloads
     */
    public function testOldPasswordIsReadFromTheRequestBody(string $class, array $body): void
    {
        $params = $this->deserialize($class, $body + ['oldPassword' => 'current-password']);

        $this->assertSame('current-password', $params->getOldPassword());
    }

    /**
     * @dataProvider payloads
     */
    public function testRequestBodyWithoutOldPasswordIsStillAccepted(string $class, array $body): void
    {
        $params = $this->deserialize($class, $body);

        $this->assertNull($params->getOldPassword());
        $this->assertSame('test@example.com', $params->getEmail());
    }

    public static function payloads(): array
    {
        return [
            'profile update' => [UpdateUserProfile::class, self::PROFILE],
            'user update' => [UpdateUserParameter::class, self::USER],
        ];
    }

    private function deserialize(string $class, array $body): UpdateUserProfile|UpdateUserParameter
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new JsonEncoder()]);

        return $serializer->deserialize(json_encode($body, JSON_THROW_ON_ERROR), $class, 'json');
    }
}

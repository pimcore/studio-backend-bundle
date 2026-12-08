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

namespace Pimcore\Bundle\StudioBackendBundle\User\Schema;

use OpenApi\Attributes\Items;
use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserWelcomeScreen;
use Symfony\Component\Validator\Constraints\Length;

/**
 * @internal
 */
#[Schema(
    title: 'User Profile',
    description: 'Schema to update a current User Profile.',
    required: [
        'firstname',
        'lastname',
        'email',
        'language',
        'dateTimeLocale',
        'welcomeScreen',
        'memorizeTabs',
        'contentLanguages',
        'keyBindings',
    ],
    type: 'object'
)]
final readonly class UpdateUserProfile
{
    public function __construct(
        #[Property(description: 'Firstname of the User', type: 'string', example: '', nullable: true)]
        private ?string $firstname,
        #[Property(description: 'Lastname of the User', type: 'string', example: '', nullable: true)]
        private ?string $lastname,
        #[Property(description: 'Email of the User', type: 'string', example: '', nullable: true)]
        private ?string $email,
        #[Property(description: 'Language of the User', type: 'string', example: 'de')]
        private string $language,
        #[Property(description: 'Date Time Locale for the User', type: 'string', example: '', nullable: true)]
        private ?string $dateTimeLocale,
        #[Property(description: 'Show Welcome Screen', type: 'boolean', example: true)]
        private bool $welcomeScreen,
        #[Property(description: 'Memorize Tabs', type: 'boolean', example: true)]
        private bool $memorizeTabs,
        #[Property(
            description: 'List of available content Language already sorted.',
            type: 'object',
            example: ['de', 'en']
        )]
        private array $contentLanguages,
        #[Property(description: 'Key Bindings', type: 'array', items: new Items(ref: KeyBinding::class))]
        private array $keyBindings,
        #[Property(description: 'Theme of the User', type: 'string', example: 'default')]
        private string $theme = 'default',
        #[Property(
            description: 'Welcome screen after login as `<provider>:<id>`; omit or null keeps it, empty clears it',
            type: 'string',
            maxLength: UserWelcomeScreen::MAX_TARGET_LENGTH,
            example: 'studio-dashboards:019c7555_49f6_712b_af5f_bd0c22b3d1f7',
            nullable: true
        )]
        #[Length(max: UserWelcomeScreen::MAX_TARGET_LENGTH)]
        private ?string $welcomeScreenTarget = null,
        #[Property(
            description: 'Current password of the user, needed to change the email.',
            type: 'string',
            example: null,
            nullable: true
        )]
        private ?string $oldPassword = null,
    ) {
    }

    public function getFirstname(): ?string
    {
        return $this->firstname;
    }

    public function getLastname(): ?string
    {
        return $this->lastname;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function getDateTimeLocale(): ?string
    {
        return $this->dateTimeLocale;
    }

    public function getTheme(): string
    {
        return $this->theme;
    }

    public function getOldPassword(): ?string
    {
        return $this->oldPassword;
    }

    public function isWelcomeScreen(): bool
    {
        return $this->welcomeScreen;
    }

    public function isMemorizeTabs(): bool
    {
        return $this->memorizeTabs;
    }

    public function getContentLanguages(): array
    {
        return $this->contentLanguages;
    }

    /**
     * @return KeyBinding[]
     */
    public function getKeyBindings(): array
    {
        return $this->keyBindings;
    }

    public function getWelcomeScreenTarget(): ?string
    {
        return $this->welcomeScreenTarget;
    }
}

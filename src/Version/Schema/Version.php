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

namespace Pimcore\Bundle\StudioBackendBundle\Version\Schema;

use OpenApi\Attributes\Property;
use OpenApi\Attributes\Schema;
use Pimcore\Bundle\StudioBackendBundle\Util\Schema\AdditionalAttributesInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\AdditionalAttributesTrait;

#[Schema(
    title: 'Version',
    required: [
        'id', 'cid', 'ctype', 'note', 'date', 'public', 'published', 'versionCount', 'autosave', 'user', 'draft',
    ],
    type: 'object'
)]
final class Version implements AdditionalAttributesInterface
{
    use AdditionalAttributesTrait;

    public function __construct(
        #[Property(description: 'version ID', type: 'integer', example: 2)]
        private readonly int $id,
        #[Property(description: 'element ID', type: 'integer', example: 10)]
        private readonly int $cid,
        #[Property(description: 'element type', type: 'string', example: 'object')]
        private readonly string $ctype,
        #[Property(description: 'note', type: 'string', example: 'some note')]
        private readonly string $note,
        #[Property(description: 'date', type: 'integer', example: 1712823182)]
        private readonly int $date,
        #[Property(description: 'public', type: 'bool', example: false)]
        private readonly bool $public,
        #[Property(description: 'published', type: 'bool', example: false)]
        private readonly bool $published,
        #[Property(description: 'version count', type: 'integer', example: 10)]
        private readonly int $versionCount,
        #[Property(description: 'autosave', type: 'bool', example: false)]
        private readonly bool $autosave,
        #[Property(description: 'user', type: VersionUser::class, example: '{"id":2,"name":"John Doe"}')]
        private readonly VersionUser $user,
        #[Property(description: 'scheduled', type: 'integer', example: null, nullable: true)]
        private readonly ?int $scheduled,
        #[Property(description: 'coauthor type', type: 'string', example: 'agent', nullable: true)]
        private readonly ?string $coauthorType = null,
        #[Property(description: 'coauthor', type: 'string', example: 'product-data-agent', nullable: true)]
        private readonly ?string $coauthor = null,
        #[Property(
            description: 'draft: newer than the saved state of the element and not an auto-save version',
            type: 'bool',
            example: false
        )]
        private readonly bool $draft = false
    ) {

    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getCid(): int
    {
        return $this->cid;
    }

    public function getCtype(): string
    {
        return $this->ctype;
    }

    public function getNote(): string
    {
        return $this->note;
    }

    public function getDate(): int
    {
        return $this->date;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function getVersionCount(): int
    {
        return $this->versionCount;
    }

    public function isAutosave(): bool
    {
        return $this->autosave;
    }

    public function getUser(): VersionUser
    {
        return $this->user;
    }

    public function getScheduled(): ?int
    {
        return $this->scheduled;
    }

    public function getCoauthorType(): ?string
    {
        return $this->coauthorType;
    }

    public function getCoauthor(): ?string
    {
        return $this->coauthor;
    }

    public function isDraft(): bool
    {
        return $this->draft;
    }
}

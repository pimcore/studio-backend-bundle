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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Note\Repository;

use Codeception\Test\Unit;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\NoteResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Note\Repository\NoteRepository;
use Pimcore\Bundle\StudioBackendBundle\Note\Service\FilterServiceInterface;
use Pimcore\Model\Element\Note;
use Pimcore\Model\Element\Note\Dao;

final class NoteRepositoryTest extends Unit
{
    private function daoExpecting(InvocationOrder $expectation): Dao
    {
        $dao = $this->createMock(Dao::class);
        $dao->expects($expectation)->method('delete');

        return $dao;
    }

    private function buildRepository(?Note $note): NoteRepository
    {
        $resolver = $this->createMock(NoteResolverInterface::class);
        $resolver->method('getById')->willReturn($note);

        return new NoteRepository($resolver, $this->createMock(FilterServiceInterface::class));
    }

    public function testDeleteLockedNoteIsRefused(): void
    {
        $note = new Note();
        $note->setLocked(true);

        $this->expectException(ForbiddenException::class);
        $this->buildRepository($note)->deleteNote(1);
    }

    public function testDeleteUnlockedNoteIsNotRefused(): void
    {
        $note = new Note();
        $note->setLocked(false);
        $note->setDao($this->daoExpecting($this->once()));

        $this->buildRepository($note)->deleteNote(1);
    }

    public function testDeleteLockedNoteNeverPersists(): void
    {
        $note = new Note();
        $note->setLocked(true);
        $note->setDao($this->daoExpecting($this->never()));

        $this->expectException(ForbiddenException::class);
        $this->buildRepository($note)->deleteNote(1);
    }

    public function testDeleteMissingNoteThrowsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->buildRepository(null)->deleteNote(99);
    }
}

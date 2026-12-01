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
use Exception;
use Pimcore\Bundle\StaticResolverBundle\Models\Element\NoteResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementSavingFailedException;
use Pimcore\Bundle\StudioBackendBundle\Note\MappedParameter\NoteElementParameters;
use Pimcore\Bundle\StudioBackendBundle\Note\Repository\NoteRepository;
use Pimcore\Bundle\StudioBackendBundle\Note\Schema\CreateNote;
use Pimcore\Bundle\StudioBackendBundle\Note\Service\FilterServiceInterface;
use Pimcore\Model\AbstractModel;
use Pimcore\Model\Dao\DaoInterface;
use Pimcore\Model\Element\Note;
use Pimcore\Model\UserInterface;
use ReflectionProperty;

final class NoteRepositoryTest extends Unit
{
    private array $daoClassCache = [];

    public function _before(): void
    {
        $this->daoClassCache = $this->daoClassCacheProperty()->getValue();
    }

    public function _after(): void
    {
        $this->daoClassCacheProperty()->setValue(null, $this->daoClassCache);
    }

    public function testFailedSaveReportsTheCauseAndKeepsIt(): void
    {
        $cause = new Exception('Lock wait timeout exceeded');
        $this->failNoteSaveWith($cause);

        $exception = $this->createFailingNote();

        $this->assertSame('Failed to save new element: Lock wait timeout exceeded', $exception->getMessage());
        $this->assertSame($cause, $exception->getPrevious());
        $this->assertSame(500, $exception->getStatusCode());
    }

    public function testFailedSaveWithoutCauseMessage(): void
    {
        $cause = new Exception();
        $this->failNoteSaveWith($cause);

        $exception = $this->createFailingNote();

        $this->assertSame('Failed to save new element: ', $exception->getMessage());
        $this->assertSame($cause, $exception->getPrevious());
    }

    private function createFailingNote(): ElementSavingFailedException
    {
        $repository = new NoteRepository(
            $this->makeEmpty(NoteResolverInterface::class),
            $this->makeEmpty(FilterServiceInterface::class)
        );

        try {
            $repository->createNote(
                new NoteElementParameters('data-object', 1),
                new CreateNote('title', 'description', 'content'),
                $this->makeEmpty(UserInterface::class, ['getId' => 1])
            );
        } catch (ElementSavingFailedException $exception) {
            return $exception;
        }

        $this->fail('Expected the note save to fail');
    }

    /**
     * The repository creates the note itself, so the failure is injected through the DAO the model resolves.
     */
    private function failNoteSaveWith(Exception $cause): void
    {
        $dao = new class() implements DaoInterface {
            // static: the model creates its own instance of this class
            public static ?Exception $cause = null;

            public function setModel(AbstractModel $model): static
            {
                return $this;
            }

            public function configure(): void
            {
                // no database connection in a unit test
            }

            public function save(): void
            {
                throw self::$cause;
            }
        };
        $dao::$cause = $cause;

        $this->daoClassCacheProperty()->setValue(null, [Note::class => $dao::class] + $this->daoClassCache);
    }

    private function daoClassCacheProperty(): ReflectionProperty
    {
        return new ReflectionProperty(AbstractModel::class, 'daoClassCache');
    }
}

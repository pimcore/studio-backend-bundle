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

namespace Pimcore\Bundle\StudioBackendBundle\Tests\Unit\Exception\Api;

use Closure;
use Codeception\Test\Unit;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\InvalidArgumentException as DbalException;
use Doctrine\DBAL\Query\QueryBuilder;
use PDOException;
use Pimcore;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\Asset\AssetSearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\Search\SearchService\Document\DocumentSearchServiceInterface;
use Pimcore\Bundle\GenericDataIndexBundle\Service\SearchIndex\IndexQueue\SynchronousProcessingServiceInterface;
use Pimcore\Bundle\GenericExecutionEngineBundle\Agent\JobExecutionAgentInterface;
use Pimcore\Bundle\SeoBundle\Redirect\Csv;
use Pimcore\Bundle\StaticResolverBundle\Db\DbResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Lib\CacheResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\ClassDefinitionServiceResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\RecycleBin\ItemResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Tag\TagResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Tool\StorageResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\Seo\Repository\RedirectsRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Bundle\Seo\Service\CsvService as SeoCsvService;
use Pimcore\Bundle\StudioBackendBundle\Cache\Service\CacheService;
use Pimcore\Bundle\StudioBackendBundle\Class\MappedParameter\UpdateParameters;
use Pimcore\Bundle\StudioBackendBundle\Class\Repository as ClassRepositories;
use Pimcore\Bundle\StudioBackendBundle\Class\Service\IdentifierService;
use Pimcore\Bundle\StudioBackendBundle\ClassificationStore\Repository\CollectionRelationsRepository;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Adapter\AssetSearchAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Adapter\DocumentSearchAdapter;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\AssetQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\DataIndex\Query\DocumentQueryInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\DocumentServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Document\Service\TranslationService;
use Pimcore\Bundle\StudioBackendBundle\Element\Service\ElementDeleteService;
use Pimcore\Bundle\StudioBackendBundle\Email\Repository\BlocklistRepository;
use Pimcore\Bundle\StudioBackendBundle\Email\Schema\EmailAddressParameter;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\EmailLogServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\EmailSendService;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\MailService;
use Pimcore\Bundle\StudioBackendBundle\Email\Service\MailServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\AbstractApiException;
use Pimcore\Bundle\StudioBackendBundle\ExecutionEngine\Service\ExecutionEngineService;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Context\McpCallContextInterface;
use Pimcore\Bundle\StudioBackendBundle\RecycleBin\Service\RecycleBinService;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\FolderRepositoryInterface as RoleFolderRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepository;
use Pimcore\Bundle\StudioBackendBundle\Role\Repository\RoleRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Role\Service as RoleServices;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\LanguageServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Tag\Repository\TagRepository;
use Pimcore\Bundle\StudioBackendBundle\Translation\MappedParameter\CsvSettingsParameter;
use Pimcore\Bundle\StudioBackendBundle\Translation\Service\ImportService;
use Pimcore\Bundle\StudioBackendBundle\Unit\MappedParameter\UpdateUnitParameters;
use Pimcore\Bundle\StudioBackendBundle\Unit\Repository\QuantityValueRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\Unit\Service\QuantityValueService;
use Pimcore\Bundle\StudioBackendBundle\User\MappedParameter\CreateParameter;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserFolderRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepository;
use Pimcore\Bundle\StudioBackendBundle\User\Repository\UserRepositoryInterface;
use Pimcore\Bundle\StudioBackendBundle\User\Service as UserServices;
use Pimcore\Bundle\StudioBackendBundle\Version\MappedParameter\UpdateVersionParameter;
use Pimcore\Bundle\StudioBackendBundle\Version\Publisher\DocumentVersionPublisher;
use Pimcore\Bundle\StudioBackendBundle\Version\Repository\VersionRepository;
use Pimcore\Config;
use Pimcore\Mail;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\CustomLayout;
use Pimcore\Model\DataObject\Fieldcollection\Definition as FieldCollectionDefinition;
use Pimcore\Model\DataObject\QuantityValue\Unit as QuantityValueUnit;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Document\Service as CoreDocumentService;
use Pimcore\Model\Element\Recyclebin\Item;
use Pimcore\Model\Element\Tag;
use Pimcore\Model\Tool\Email\Log;
use Pimcore\Model\User;
use Pimcore\Model\User\Role;
use Pimcore\Model\UserInterface;
use Pimcore\Model\Version;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;

/**
 * Each case makes the database fail underneath one service method and expects the API exception
 * to keep that database error as its cause.
 *
 * @internal
 */
final class DatabaseCauseKeptByServicesTest extends Unit
{
    private const FAILURE = 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded';

    private Throwable $failure;

    private ?KernelInterface $kernel = null;

    protected function _before(): void
    {
        $this->failure = new PDOException(self::FAILURE);
        $this->kernel = Pimcore::getKernel();
    }

    protected function _after(): void
    {
        (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(null, $this->kernel);
        Config::setSystemConfiguration(null);
    }

    public function testRepositoriesKeepTheDatabaseError(): void
    {
        $this->breakModelLayer();
        $roles = $this->service(RoleRepository::class);
        $users = $this->service(UserRepository::class);

        $this->assertCauseKept(static fn () => $roles->getRoles());
        $this->assertCauseKept(static fn () => $roles->getRoleListingWithFolderByParentId(1));
        $this->assertCauseKept(static fn () => $roles->searchRoles('a'));
        $this->assertCauseKept(fn () => $roles->updateRole($this->failing(Role::class, 'save')));
        $this->assertCauseKept(fn () => $users->updateUser($this->failing(UserInterface::class, 'save')));
        $this->assertCauseKept(static fn () => $users->getUsers());
        $this->assertCauseKept(static fn () => $users->searchUser('a'));

        $tags = $this->service(TagRepository::class, [
            'tagResolver' => $this->makeEmpty(TagResolverInterface::class, [
                'getById' => $this->service(Tag::class),
            ]),
        ]);
        $this->assertCauseKept(static fn () => $tags->deleteTag(1));

        $versions = $this->service(VersionRepository::class, [
            'mcpCallContext' => $this->makeEmpty(McpCallContextInterface::class),
        ]);
        $this->assertCauseKept(fn () => $this->call(
            $versions,
            'updateVersion',
            $this->service(Version::class, ['id' => 1]),
            new UpdateVersionParameter()
        ));

        $blocklist = $this->service(BlocklistRepository::class);
        $this->assertCauseKept(fn () => $this->call($blocklist, 'createNewEntry', 'a@example.com'));

        $this->failure = new DbalException(self::FAILURE);
        $relations = $this->service(CollectionRelationsRepository::class, [
            'dbResolver' => $this->makeEmpty(DbResolverInterface::class, [
                'get' => $this->makeEmpty(Connection::class, [
                    'createQueryBuilder' => $this->failing(QueryBuilder::class, 'executeQuery'),
                ]),
            ]),
        ]);
        $this->assertCauseKept(static fn () => $relations->getCollectionIdsWith([1]));
    }

    public function testClassDefinitionImportsKeepTheDatabaseError(): void
    {
        $resolver = ['classDefinitionServiceResolver' => $this->broken(ClassDefinitionServiceResolverInterface::class)];

        $classes = $this->service(ClassRepositories\ClassDefinitionRepository::class, $resolver);
        $class = $this->service(ClassDefinition::class, ['name' => 'a']);
        $this->assertCauseKept(static fn () => $classes->importFromJson($class, '{}'));
        $this->assertCauseKept(static fn () => $classes->update(
            $class,
            new UpdateParameters([], ['modificationDate' => null, 'name' => 'a'])
        ));

        $layouts = $this->service(ClassRepositories\CustomLayoutRepository::class, $resolver);
        $layout = $this->failing(CustomLayout::class, 'save');
        $this->assertCauseKept(static fn () => $layouts->importCustomLayoutFromJson(
            $layout,
            '{"layoutDefinitions": null}'
        ));
        $this->assertCauseKept(static fn () => $layouts->updateCustomLayout($layout, new UpdateParameters([], [])));

        $collections = $this->service(ClassRepositories\FieldCollectionRepository::class, $resolver);
        $definition = $this->makeEmpty(FieldCollectionDefinition::class);
        $this->assertCauseKept(static fn () => $collections->importFromJson($definition, '{}'));

        $this->failure = new DbalException(self::FAILURE);
        $identifiers = $this->service(IdentifierService::class, [
            'dbResolver' => $this->broken(DbResolverInterface::class),
        ]);
        $this->assertCauseKept(fn () => $this->call($identifiers, 'getSuggestedClassIdentifier'));
        $this->assertCauseKept(fn () => $this->call($identifiers, 'getExistingClassIdentifiers'));
    }

    public function testRoleAndUserServicesKeepTheDatabaseError(): void
    {
        $admin = $this->makeEmpty(UserInterface::class, ['isAdmin' => true]);
        $security = $this->makeEmpty(SecurityServiceInterface::class, ['getCurrentUser' => $admin]);
        $parameters = new CreateParameter(0, 'name');

        $folders = $this->service(RoleServices\FolderService::class, [
            'folderRepository' => $this->broken(RoleFolderRepositoryInterface::class, ['getFolderById']),
        ]);
        $this->assertCauseKept(static fn () => $folders->deleteFolder(1));
        $this->assertCauseKept(static fn () => $folders->createFolder($parameters));

        $roles = $this->service(RoleServices\RoleService::class, [
            'roleRepository' => $this->broken(RoleRepositoryInterface::class, ['getRoleById']),
        ]);
        $this->assertCauseKept(static fn () => $roles->deleteRole(1));
        $this->assertCauseKept(static fn () => $roles->createRole($parameters));

        $users = $this->service(UserServices\UserService::class, [
            'securityService' => $security,
            'userRepository' => $this->broken(UserRepositoryInterface::class, ['getPersonById']),
        ]);
        $this->assertCauseKept(static fn () => $users->deleteUser(1));
        $this->assertCauseKept(static fn () => $users->createUser($parameters));

        $userFolders = $this->service(UserServices\UserFolderService::class, [
            'securityService' => $security,
            'userFolderRepository' => $this->broken(UserFolderRepositoryInterface::class, ['getUserFolderById']),
        ]);
        $this->assertCauseKept(static fn () => $userFolders->deleteUserFolderById(1));
        $this->assertCauseKept(static fn () => $userFolders->createUserFolder($parameters));
    }

    public function testElementServicesKeepTheDatabaseError(): void
    {
        $element = $this->makeEmpty(Document::class, [
            'isAllowed' => true,
            'getId' => 1,
            'delete' => fn () => throw $this->failure,
        ]);
        $deletion = $this->service(ElementDeleteService::class, [
            'synchronousProcessingService' => $this->makeEmpty(SynchronousProcessingServiceInterface::class),
        ]);
        $user = $this->service(User::class);
        $this->assertCauseKept(static fn () => $deletion->deleteElement($element, $user, true));

        $publisher = $this->service(DocumentVersionPublisher::class, [
            'documentResolver' => $this->makeEmpty(DocumentResolverInterface::class, [
                'getById' => $this->makeEmpty(Document::class, ['getKey' => 'a', 'getPath' => '/']),
            ]),
        ]);
        $this->assertCauseKept(fn () => $publisher->publish(
            $this->makeEmpty(Document::class, ['getId' => 1, 'save' => fn () => throw $this->failure]),
            $this->makeEmpty(UserInterface::class)
        ));

        $recycleBin = $this->service(RecycleBinService::class, [
            'itemResolver' => $this->makeEmpty(ItemResolverInterface::class, [
                'getById' => $this->failing(Item::class, 'delete'),
            ]),
        ]);
        $this->assertCauseKept(static fn () => $recycleBin->deleteItem(1));

        $translations = $this->service(TranslationService::class, [
            'securityService' => $this->makeEmpty(SecurityServiceInterface::class),
            'documentService' => $this->makeEmpty(DocumentServiceInterface::class, [
                'getDocumentElement' => $this->makeEmpty(Document::class, [
                    'getId' => 1,
                    'getProperty' => 'en',
                ]),
            ]),
            'coreDocumentService' => $this->failing(CoreDocumentService::class, '__call'),
        ]);
        $this->assertCauseKept(static fn () => $translations->getTranslationParent(1, 'en'));
        $this->assertCauseKept(static fn () => $translations->getDocumentTranslations(1));
        $this->assertCauseKept(static fn () => $translations->addDocumentTranslation(1, 2));
        $this->assertCauseKept(static fn () => $translations->removeDocumentTranslation(1, 2));
    }

    public function testSearchAndSystemServicesKeepTheDatabaseError(): void
    {
        $assets = $this->service(AssetSearchAdapter::class, [
            'searchService' => $this->broken(AssetSearchServiceInterface::class),
        ]);
        $this->assertCauseKept(fn () => $assets->searchAssets($this->makeEmpty(AssetQueryInterface::class)));

        $documents = $this->service(DocumentSearchAdapter::class, [
            'searchService' => $this->broken(DocumentSearchServiceInterface::class),
        ]);
        $this->assertCauseKept(fn () => $documents->searchDocuments($this->makeEmpty(DocumentQueryInterface::class)));

        $cache = $this->service(CacheService::class, [
            'cacheResolver' => $this->broken(CacheResolverInterface::class),
            'storageResolver' => $this->broken(StorageResolverInterface::class),
        ]);
        $this->assertCauseKept(static fn () => $cache->clearOutputCache());
        $this->assertCauseKept(static fn () => $cache->clearTemporaryFiles());

        $jobs = $this->service(ExecutionEngineService::class, [
            'jobExecutionAgent' => $this->makeEmpty(JobExecutionAgentInterface::class, [
                'isInteractionAllowed' => true,
                'cancelJobRun' => fn () => throw $this->failure,
            ]),
            'securityService' => $this->makeEmpty(SecurityServiceInterface::class, [
                'getCurrentUser' => $this->makeEmpty(UserInterface::class, ['getId' => 1]),
            ]),
        ]);
        $this->assertCauseKept(static fn () => $jobs->abortAction(1));

        $redirects = $this->service(SeoCsvService::class, [
            'repository' => $this->makeEmpty(RedirectsRepositoryInterface::class),
            'csvService' => $this->broken(Csv::class, only: ['createExportWriter', 'import']),
        ]);
        $this->assertCauseKept(static fn () => $redirects->exportRedirects());
        $this->assertCauseKept(static fn () => $redirects->importRedirects('redirects.csv'));
    }

    public function testMailAndUnitServicesKeepTheDatabaseError(): void
    {
        $mailService = $this->service(MailService::class);
        $this->assertCauseKept(fn () => $mailService->setMailDocumentContent(
            $this->makeEmpty(Email::class),
            $this->failing(Mail::class, 'setDocument')
        ));

        $mail = $this->broken(Mail::class, only: ['send', 'sendWithoutRendering']);
        $sending = $this->service(EmailSendService::class, [
            'emailLogService' => $this->makeEmpty(EmailLogServiceInterface::class, [
                'getEntry' => $this->makeEmpty(Log::class),
                'getEmailFromLogEntry' => $mail,
            ]),
            'mailService' => $this->makeEmpty(MailServiceInterface::class),
        ]);
        $this->assertCauseKept(static fn () => $sending->resendEmail(1));
        $this->assertCauseKept(static fn () => $sending->forwardEmail(1, new EmailAddressParameter('a@example.com')));

        $units = $this->service(QuantityValueService::class, [
            'quantityValueRepository' => $this->makeEmpty(QuantityValueRepositoryInterface::class, [
                'getUnitById' => $this->makeEmpty(QuantityValueUnit::class, [
                    'save' => fn () => throw $this->failure,
                    'delete' => fn () => throw $this->failure,
                ]),
            ]),
        ]);
        $this->assertCauseKept(fn () => $units->updateUnit('m', new UpdateUnitParameters()));
        $this->assertCauseKept(static fn () => $units->deleteUnit('m'));
    }

    public function testTranslationImportKeepsTheDatabaseError(): void
    {
        $this->breakModelLayer();
        Config::setSystemConfiguration(['translations' => ['domains' => ['messages']]]);
        $import = $this->service(ImportService::class, [
            'securityService' => $this->makeEmpty(SecurityServiceInterface::class),
            // The domain check has read the allow-list by now; core must see no system configuration
            // and reach the broken model layer, as it does without the check.
            'languageService' => $this->makeEmpty(LanguageServiceInterface::class, [
                'validateAdminPermission' => static fn () => Config::setSystemConfiguration(null),
            ]),
            'config' => new Config(),
        ]);

        $this->assertCauseKept(fn () => $import->import(
            new UploadedFile(__FILE__, 'translations.csv', test: true),
            'messages',
            new CsvSettingsParameter()
        ));
    }

    private function assertCauseKept(Closure $action): void
    {
        try {
            $action();
        } catch (Throwable $exception) {
            $this->assertInstanceOf(AbstractApiException::class, $exception, (string) $exception);
            $this->assertSame($this->failure, $exception->getPrevious(), (string) $exception);

            return;
        }

        $this->fail('No exception was thrown');
    }

    /**
     * Static model access ends in the container, which fails like an unreachable database.
     */
    private function breakModelLayer(): void
    {
        $container = $this->broken(SymfonyContainerInterface::class);
        (new ReflectionProperty(Pimcore::class, 'kernel'))->setValue(
            null,
            $this->makeEmpty(KernelInterface::class, ['getContainer' => $container])
        );
    }

    /**
     * An instance with only the collaborators the method under test reaches.
     */
    private function service(string $class, array $properties = []): object
    {
        $reflection = new ReflectionClass($class);
        $service = $reflection->newInstanceWithoutConstructor();
        foreach ($properties as $name => $value) {
            $reflection->getProperty($name)->setValue($service, $value);
        }

        return $service;
    }

    private function call(object $service, string $method, mixed ...$arguments): mixed
    {
        return (new ReflectionMethod($service, $method))->invoke($service, ...$arguments);
    }

    private function failing(string $class, string $method): object
    {
        return $this->makeEmpty($class, [$method => fn () => throw $this->failure]);
    }

    /**
     * A collaborator whose methods (all, or `only`) fail with the database error, except the `working` ones.
     */
    private function broken(string $class, array $working = [], ?array $only = null): object
    {
        $methods = $only ?? array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass($class))->getMethods()
        );
        $failing = array_fill_keys(array_diff($methods, $working), fn () => throw $this->failure);

        return $this->makeEmpty($class, $failing);
    }
}

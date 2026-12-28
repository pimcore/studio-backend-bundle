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

namespace Pimcore\Bundle\StudioBackendBundle\Gdpr\Provider;

use Pimcore\Bundle\GenericDataIndexBundle\Enum\Search\SortDirection;
use Pimcore\Bundle\StaticResolverBundle\Models\User\UserResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Filter\MappedParameter\FilterParameter;
use Pimcore\Bundle\StudioBackendBundle\Gdpr\Schema\GdprDataRow;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Constant\UserPermissions;
use Pimcore\Db;
use Pimcore\Model\User;
use Pimcore\Model\User\Listing;
use function array_key_exists;
use function is_array;

/**
 * @internal
 */
final readonly class PimcoreUserProvider implements DataProviderInterface
{
    private const array EXCLUDED_KEYS = ['password', 'passwordRecoveryToken'];

    private const array TWO_FACTOR_EXPORT_KEYS = ['enabled', 'required', 'type'];

    public function __construct(
        private string $logsDir,
        private SecurityServiceInterface $securityService,
        private UserResolverInterface $userResolver,
        array $gdprConfig = []
    ) {

    }

    /**
     * {@inheritdoc}
     */
    public function findData(FilterParameter $filter): Collection
    {
        $listing = new Listing();
        $listing->setCondition('`type` = :type', ['type' => 'user']);

        if (!$this->securityService->getCurrentUser()->isAdmin()) {
            $listing->addConditionParam('`admin` = 0');
        }

        $idFilter = $filter->getSimpleColumnFilterByType('id');
        if ($idFilter !== null) {
            $listing->addConditionParam(
                'id = :id',
                ['id' => $idFilter->getFilterValue()]
            );
        }

        $firstnameFilter = $filter->getSimpleColumnFilterByType('firstname');
        if ($firstnameFilter !== null) {
            $listing->addConditionParam(
                'firstname LIKE :firstname',
                ['firstname' => '%' . $firstnameFilter->getFilterValue() . '%']
            );
        }

        $lastnameFilter = $filter->getSimpleColumnFilterByType('lastname');
        if ($lastnameFilter !== null) {
            $listing->addConditionParam(
                'lastname LIKE :lastname',
                ['lastname' => '%' . $lastnameFilter->getFilterValue() . '%']
            );
        }

        $emailFilter = $filter->getSimpleColumnFilterByType('email');
        if ($emailFilter !== null) {
            $listing->addConditionParam(
                'email LIKE :email',
                ['email' => '%' . $emailFilter->getFilterValue() . '%']
            );
        }

        $this->applySearchOptions($listing, $filter);

        $users = $listing->getUsers();

        $rows = array_map(
            fn ($user) => new GdprDataRow(
                [
                    'id' => $user->getId(),
                    'name' => $user->getName(),
                    'firstname' => $user->getFirstname(),
                    'lastname' => $user->getLastname(),
                    'email' => $user->getEmail(),
                     '__gdprIsDeletable' => $user->getId() !== $this->securityService->getCurrentUser()->getId(),
                ]
            ),
            $users
        );

        return new Collection(
            totalItems: $listing->getTotalCount(),
            items: $rows
        );
    }

    private function applySearchOptions(Listing $listing, FilterParameter $options): void
    {
        $listing->setOffset($options->getStart());
        $listing->setLimit($options->getPageSize());

        $sortFilter = $options->getSortFilter();

        if ($sortFilter->getKey() && $sortFilter->getDirection()) {
            $listing->setOrderKey($sortFilter->getKey());
            $listing->setOrder(
                strtolower($sortFilter->getDirection()) === SortDirection::DESC->value
                    ? SortDirection::DESC->value
                    : SortDirection::ASC->value
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getSingleItemForDownload(int $id): array
    {
        $user = $this->userResolver->getById($id);

        if (!$user) {
            throw new NotFoundException('Pimcore User', $id);
        }

        if ($user->isAdmin() && !$this->securityService->getCurrentUser()->isAdmin()) {
            throw new ForbiddenException('Only admins can export other admins');
        }

        $userData = $user->getObjectVars();

        foreach (self::EXCLUDED_KEYS as $key) {
            unset($userData[$key]);
        }

        if (array_key_exists('twoFactorAuthentication', $userData)) {
            $twoFactor = $userData['twoFactorAuthentication'];
            $userData['twoFactorAuthentication'] = is_array($twoFactor)
                ? array_intersect_key($twoFactor, array_flip(self::TWO_FACTOR_EXPORT_KEYS))
                : [];
        }

        $userData['versions'] = $this->getVersionDataForUser($user);
        $userData['usageLog'] = $this->getUsageLogDataForUser($user);

        return $userData;
    }

    protected function getVersionDataForUser(User\AbstractUser $user): array
    {
        return Db::get()->fetchAllAssociative(
            "SELECT ctype, cid, note, FROM_UNIXTIME(`date`) AS 'date'
            FROM versions
            WHERE userId = ?",
            [$user->getId()]
        );
    }

    protected function getUsageLogDataForUser(User\AbstractUser $user): array
    {
        $pattern = ' [' . $user->getId() . ',';
        $matches = [];

        $this->readPlainFile($this->logsDir . '/usage.log', $pattern, $matches);

        $archiveFiles = glob($this->logsDir . '/usage-archive-*.log.gz');
        foreach ($archiveFiles as $archiveFile) {
            $this->readGzFile($archiveFile, $pattern, $matches);
        }

        return $matches;
    }

    private function readPlainFile(string $file, string $pattern, array &$matches): void
    {
        $handle = @fopen($file, 'r');
        if ($handle) {
            while (!feof($handle)) {
                $buffer = fgets($handle);
                if ($buffer && str_contains($buffer, $pattern)) {
                    $matches[] = $buffer;
                }
            }
            fclose($handle);
        }
    }

    private function readGzFile(string $file, string $pattern, array &$matches): void
    {
        $handle = @gzopen($file, 'r');
        if ($handle) {
            while (!feof($handle)) {
                $buffer = fgets($handle);
                if ($buffer && str_contains($buffer, $pattern)) {
                    $matches[] = $buffer;
                }
            }
            fclose($handle);
        }
    }

    public function getName(): string
    {
        return 'Pimcore Users';
    }

    public function getKey(): string
    {
        return 'pimcore_users';
    }

    public function getSortPriority(): int
    {
        return 5;
    }

    /**
     * {@inheritdoc}
     */
    public function getRequiredPermissions(): array
    {
        return [UserPermissions::USER_MANAGEMENT->value];
    }
}

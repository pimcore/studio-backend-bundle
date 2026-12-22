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

namespace Pimcore\Bundle\StudioBackendBundle\Grid\Service;

use Exception;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidElementTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\InvalidQueryTypeException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\UserNotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnCollectorInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnDefinitionInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\Column\ColumnResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Grid\MappedParameter\AdvancedColumnPreviewParameter;
use Pimcore\Bundle\StudioBackendBundle\Grid\MappedParameter\GridParameter;
use Pimcore\Bundle\StudioBackendBundle\Grid\Schema\ColumnData;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\Collection\ColumnCollection;
use Pimcore\Bundle\StudioBackendBundle\Grid\Util\ProvidedGridElement;
use Pimcore\Bundle\StudioBackendBundle\Response\Collection;
use Pimcore\Bundle\StudioBackendBundle\Response\StudioElementInterface;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\UserInterface;

/**
 * @internal
 */
interface GridServiceInterface
{
    public function getDocumentGridColumns(): ColumnCollection;

    public function getDataObjectGridColumns(ClassDefinition $classDefinition): ColumnCollection;

    /**
     * Whether the given (or, if omitted, the current) user is allowed to view the given locale
     * for the given element, based on the "Viewable Languages" workspace permission. Non-object
     * elements are always considered viewable.
     *
     * Callers reading a localized field MUST pass $isLocalizedField = true: a localized field
     * read without an explicit locale implicitly resolves to the current request locale or the
     * default language (Localizedfield::getLanguage()), so a null $locale is then authorized
     * against that effective locale instead of being skipped. Only for non-localized fields
     * ($isLocalizedField = false) does a null $locale mean no language is involved at all.
     */
    public function isLocaleViewableForElement(
        ElementInterface $element,
        ?string $locale,
        ?UserInterface $user = null,
        bool $isLocalizedField = false,
    ): bool;

    /**
     * The language a localized field read without an explicit locale resolves to: the request locale
     * when it is a configured language, otherwise the default language.
     */
    public function getImplicitReadLocale(): ?string;

    /**
     * Whether every language a fallback read of the given locale can reach is viewable for the
     * given (or current) user: the configured fallback languages of the locale (transitively) and
     * the default language with its own chain. isLocaleViewableForElement() only checks the locale
     * itself; when this method returns false, the value must be read with fallback values disabled
     * so that no text of a non-viewable language is returned. Always true when fallback values are
     * off, for admins, for users without language restrictions and for non-object elements.
     */
    public function areFallbackLanguagesViewableForElement(
        ElementInterface $element,
        ?string $locale,
        ?UserInterface $user = null,
        bool $isLocalizedField = false,
    ): bool;

    /**
     * A caller that already holds the core element (one built from another state than the
     * database, say) passes it as $coreElement; for every element type it is then used instead
     * of loading it by id, and columns whose resolver reads core elements take their values from it.
     *
     * @throws InvalidArgumentException|NotFoundException|ForbiddenException
     */
    public function getGridDataForElement(
        ColumnCollection $columnCollection,
        ?StudioElementInterface $element,
        string $elementType,
        int $elementId,
        bool $isExport = false,
        ?UserInterface $user = null,
        ?ElementInterface $coreElement = null,
    ): array;

    /**
     * Grid rows for one page of elements the caller provides instead of the search index.
     * Each entry supplies the row's id, lock state and permissions, each element the values.
     * The caller passes only elements the current user may view, and $totalItems counts only
     * those. The view, language and workflow permissions still apply as in the grid; an
     * element the user may not view is left out of the page, without changing $totalItems.
     * An element not saved yet carries the integer placeholder id of its entry: rows and
     * inheritance data name elements by integer id.
     *
     * @param ProvidedGridElement[] $elements
     *
     * @throws InvalidArgumentException|UserNotFoundException
     */
    public function getGridForProvidedElements(
        GridParameter $gridParameter,
        array $elements,
        int $totalItems,
        string $elementType,
    ): Collection;

    /**
     * @throws InvalidArgumentException
     */
    public function getGridValuesForElement(
        ColumnCollection $columnCollection,
        string $elementType,
        int $elementId,
        UserInterface $user
    ): array;

    /**
     * @throws InvalidArgumentException
     */
    public function getConfigurationForExport(
        array $config,
        array $columnsDefinitions,
        ?string $classId = null
    ): ColumnCollection;

    /**
     * @throws InvalidArgumentException
     * @throws InvalidQueryTypeException
     * @throws InvalidElementTypeException
     */
    public function getAssetGrid(GridParameter $gridParameter): Collection;

    /**
     * @throws NotFoundException
     * @throws InvalidQueryTypeException
     * @throws InvalidElementTypeException
     * @throws Exception
     */
    public function getDataObjectGrid(
        GridParameter $gridParameter,
        ?string $classId
    ): Collection;

    /**
     * @throws InvalidArgumentException
     * @throws InvalidQueryTypeException
     * @throws InvalidElementTypeException
     */
    public function getDocumentGrid(GridParameter $gridParameter): Collection;

    /**
     * @throws Exception
     */
    public function getPreviewOfAdvancedColumn(
        AdvancedColumnPreviewParameter $parameter,
    ): ColumnData;

    public function getColumnKeys(
        ColumnCollection $columnCollection,
        bool $withGroup = false,
        ?string $classId = null
    ): array;

    /**
     * @return array<string, ColumnDefinitionInterface>
     */
    public function getColumnDefinitions(): array;

    /**
     * @return array<string, ColumnCollectorInterface>
     */
    public function getColumnCollectors(): array;

    /**
     * @return array<string, ColumnResolverInterface>
     */
    public function getColumnResolvers(): array;
}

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

namespace Pimcore\Bundle\StudioBackendBundle\Util\Trait;

use Symfony\Component\HttpFoundation\Request;
use function rawurldecode;
use function str_starts_with;

/**
 * @internal
 */
trait StudioBackendPathTrait
{
    private function isStudioBackendPath(string $path, string $urlPrefix): bool
    {
        return str_starts_with($path, $urlPrefix);
    }

    /**
     * The path the router will actually match on.
     *
     * Request::getPathInfo() is still percent-encoded, while the router matches on the
     * decoded path (CompiledUrlMatcherTrait::doMatch() calls rawurldecode() on it), and so
     * does the path matcher of the Studio security firewall. Comparing the raw path would let
     * "/%70imcore-studio/api/..." pass the firewall and reach a Studio API route while a
     * subscriber scoped to Studio traffic skips it.
     *
     * Decoded exactly once, like the router: decoding repeatedly would claim paths the router
     * never routes to the Studio API.
     */
    private function routedPath(Request $request): string
    {
        return rawurldecode($request->getPathInfo());
    }
}

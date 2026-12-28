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

namespace Pimcore\Bundle\StudioBackendBundle\Workflow\Service;

use Pimcore\Model\Element\ElementInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use function array_keys;
use function hash;
use function implode;
use function json_encode;
use function sort;
use const JSON_THROW_ON_ERROR;

/**
 * Caches the rendered graph, as rendering starts a console and a dot process for every call.
 *
 * @internal
 */
final readonly class CachedWorkflowGraphService implements WorkflowGraphServiceInterface
{
    private const string CACHE_KEY_PREFIX = 'studio_workflow_graph_';

    public function __construct(
        private WorkflowGraphServiceInterface $inner,
        private CacheInterface $cache,
        private array $workflowsConfig,
    ) {
    }

    public function getGraph(
        ElementInterface $element,
        WorkflowInterface $workflow,
        string $format
    ): string {
        return $this->cache->get(
            $this->getCacheKey($element, $workflow, $format),
            function (ItemInterface $item) use ($element, $workflow, $format): string {
                $graph = $this->inner->getGraph($element, $workflow, $format);

                // A failed rendering returns no output, do not keep it
                if ($graph === '') {
                    $item->expiresAfter(0);
                }

                return $graph;
            }
        );
    }

    private function getCacheKey(ElementInterface $element, WorkflowInterface $workflow, string $format): string
    {
        $places = array_keys($workflow->getMarking($element)->getPlaces());
        sort($places);
        $name = $workflow->getName();

        return self::CACHE_KEY_PREFIX . hash(
            'sha256',
            $name . '|' . implode(',', $places) . '|' . $format . '|' .
            json_encode($this->workflowsConfig[$name] ?? [], JSON_THROW_ON_ERROR)
        );
    }
}

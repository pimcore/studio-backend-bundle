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

namespace Pimcore\Bundle\StudioBackendBundle\EventSubscriber;

use Pimcore\Bundle\StaticResolverBundle\Lib\PimcoreResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\DataObjectResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\DataObject\LocalizedFieldResolverInterface;
use Pimcore\Bundle\StaticResolverBundle\Models\Document\DocumentResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Util\Trait\StudioBackendPathTrait;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
final readonly class ApiContextSubscriber implements EventSubscriberInterface
{
    use StudioBackendPathTrait;

    public function __construct(
        private string $urlPrefix,
        private DataObjectResolverInterface $dataObjectResolver,
        private DocumentResolverInterface $documentResolver,
        private LocalizedFieldResolverInterface $localizedFieldResolver,
        private PimcoreResolverInterface $pimcoreResolver,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'onKernelRequest',
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // Match on the routed (decoded) path, so the context covers exactly the requests that
        // the Studio firewall and the router treat as Studio API requests.
        if (!$this->isStudioBackendPath($this->routedPath($event->getRequest()), $this->urlPrefix)) {
            return;
        }

        $this->pimcoreResolver->setAdminMode();
        $this->dataObjectResolver->setHideUnpublished(false);
        $this->documentResolver->setHideUnpublished(false);
        $this->localizedFieldResolver->setGetFallbackValues(false);
    }
}

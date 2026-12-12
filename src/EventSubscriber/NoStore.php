<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class NoStore implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['response', -128]];
    }
    public function response(ResponseEvent $event): void
    {
        if (true !== $event->getRequest()->attributes->get('_tidkula_discovery', false)) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store');
        }
    }
}

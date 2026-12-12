<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\EventSubscriber;

use App\Configuration\Settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class SecurityHeaders implements EventSubscriberInterface
{
    public function __construct(private readonly Settings $settings) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['response', -256]];
    }

    public function response(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->remove('Strict-Transport-Security');
        foreach ($this->settings->securityPolicy->headers($event->getRequest()->isSecure()) as $name => $value) {
            $headers->set($name, $value);
        }
    }
}

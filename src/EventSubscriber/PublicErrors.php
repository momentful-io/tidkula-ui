<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\EventSubscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\LocaleAwareListener;
use Symfony\Component\HttpKernel\EventListener\LocaleListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Twig\Environment;

/** Fixed public errors, including in debug mode; rendering failure has a plain fallback. */
final class PublicErrors implements EventSubscriberInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly LocaleListener $localeListener,
        private readonly LocaleAwareListener $localeAware,
    ) {}
    public static function getSubscribedEvents(): array
    {
        // DATE handles its exceptions first; UI handling precedes Symfony's logger.
        return [KernelEvents::EXCEPTION => ['exception', 5]];
    }
    public function exception(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : ($error instanceof CoreException ? $error->status : 503);
        $knownStatus = in_array($status, [400, 404, 405, 410], true);
        $text = $error instanceof CoreException && $error->budget ? 'narrow the query' : ($status >= 500 ? 'temporarily unavailable' : ($knownStatus ? Response::$statusTexts[$status] : 'Request failed'));
        $coreError = $error instanceof CoreException ? $error : null;
        $key = match ([$status, $coreError?->problem]) {
            [503, 'temporarily-unavailable'] => $coreError?->budget ? 'error.narrow_query' : 'error.unavailable',
            default => $status >= 500 ? 'error.unavailable' : ($knownStatus ? 'error.http_' . $status : 'error.request_failed'),
        };
        $clientError = $status >= 400 && $status < 500;
        $context = ['status' => $status];
        $route = $event->getRequest()->attributes->get('_route');
        if (is_string($route)) {
            $context['route'] = $route;
        }
        if ($clientError) {
            $this->logger->notice('UI request rejected.', $context);
        } else {
            $this->logger->error('UI request failed: {reason}', ['reason' => $error->getMessage(), 'exception' => $error]);
        }
        $plain = false;
        try {
            // Routing can fail before Symfony's normal locale listeners run.
            // Reuse those configured listeners; locale negotiation has one owner.
            if (!$event->getRequest()->attributes->has('_vary_by_language')) {
                $request = new RequestEvent($event->getKernel(), $event->getRequest(), $event->isMainRequest() ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST);
                $this->localeListener->onKernelRequest($request);
                $this->localeAware->onKernelRequest($request);
            }
            $body = $this->twig->render('error.html.twig', ['message' => $this->translator->trans($key), 'status' => $status, 'home' => false]);
        } catch (Throwable $rendering) {
            if ($clientError) {
                $this->logger->warning('Public error layout failed.', $context);
            } else {
                $this->logger->error('Public error layout failed.', ['exception' => $rendering]);
            }
            $body = $text;
            $plain = true;
        }
        $response = new Response($body, $status, $plain ? ['Content-Type' => 'text/plain; charset=utf-8'] : []);
        if ($error instanceof HttpExceptionInterface && isset($error->getHeaders()['Allow'])) {
            $response->headers->set('Allow', $error->getHeaders()['Allow']);
        }
        $event->setResponse($response);
    }
}

<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Settings;
use App\EventSubscriber\PublicErrors;
use App\Http\QueryParameters;
use App\Tests\Support\IsolatedProduction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\EventListener\LocaleAwareListener;
use Symfony\Component\HttpKernel\EventListener\LocaleListener;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PublicErrorsSecurityTest extends TestCase
{
    /** @return iterable<string,array{string,int,?string,bool}> */
    public static function clientFailures(): iterable
    {
        foreach ([false, true] as $brokenLayout) {
            yield 'missing route ' . (int) $brokenLayout => ['/missing-ADDRESS_MARKER?q=QUERY_MARKER', 404, null, $brokenLayout];
            yield 'invalid search ' . (int) $brokenLayout => ['/search/?q=QUERY_MARKER&invalid=PARAMETER_MARKER', 400, 'tidkula_search', $brokenLayout];
        }
    }

    #[DataProvider('clientFailures')]
    public function testClientFailuresDoNotReachAnyDiagnosticRecord(string $path, int $status, ?string $route, bool $brokenLayout): void
    {
        [$kernel, $logger, $stream] = $this->host(new RuntimeException('PRIVATE_SERVER_FAILURE'), $brokenLayout);
        try {
            $request = Request::create('https://index.example' . $path, server: ['HTTP_REFERER' => 'https://index.example/search/?q=REFERRER_MARKER']);
            $response = $kernel->handle($request);
            self::assertSame($status, $response->getStatusCode());
            $records = $logger->getLogs();
            self::assertCount($brokenLayout ? 2 : 1, $records);
            $context = ['status' => $status];
            if (null !== $route) {
                $context['route'] = $route;
            }
            foreach ($records as $record) {
                self::assertContains($record['priorityName'], [LogLevel::NOTICE, LogLevel::WARNING]);
                self::assertContains($record['message'], ['UI request rejected.', 'Public error layout failed.']);
                self::assertSame($context, $record['context']);
            }
            $logged = json_encode($records, JSON_THROW_ON_ERROR);
            foreach (['ADDRESS_MARKER', 'QUERY_MARKER', 'PARAMETER_MARKER', 'REFERRER_MARKER', 'RENDER_MARKER', 'index.example'] as $marker) {
                self::assertStringNotContainsString($marker, $logged);
                self::assertStringNotContainsString($marker, (string) $response->getContent());
            }
        } finally {
            fclose($stream);
        }
    }

    public function testServerFailureRetainsTheOriginalExceptionForPrivateDiagnostics(): void
    {
        $error = new RuntimeException('PRIVATE_SERVER_FAILURE');
        [$kernel, $logger, $stream] = $this->host($error);
        try {
            $response = $kernel->handle(Request::create('https://index.example/server/'));
            self::assertSame(503, $response->getStatusCode());
            $records = $logger->getLogs();
            self::assertCount(1, $records);
            self::assertSame(LogLevel::ERROR, $records[0]['priorityName']);
            self::assertSame($error, $records[0]['context']['exception']);
            self::assertSame($error->getMessage(), $records[0]['context']['reason']);
            self::assertStringNotContainsString('PRIVATE_SERVER_FAILURE', (string) $response->getContent());
        } finally {
            fclose($stream);
        }
    }

    public function testProductionDoesNotLogAddressesEvenWithVerboseFrameworkLogging(): void
    {
        $script = <<<'PHP'
            $_SERVER['SHELL_VERBOSITY'] = $_ENV['SHELL_VERBOSITY'] = '3';
            $kernel = new App\Kernel('prod', false);
            $statuses = [];
            foreach (['/missing-ADDRESS_MARKER?q=QUERY_MARKER', '/search/?q=QUERY_MARKER&invalid=PARAMETER_MARKER'] as $path) {
                $request = Symfony\Component\HttpFoundation\Request::create('https://index.example' . $path, server: ['HTTP_REFERER' => 'https://index.example/search/?q=REFERRER_MARKER']);
                $response = $kernel->handle($request);
                $statuses[] = $response->getStatusCode();
                $kernel->terminate($request, $response);
            }
            echo json_encode($statuses, JSON_THROW_ON_ERROR);
            PHP;
        $project = new IsolatedProduction();
        try {
            $process = $project->process($script);
            $process->mustRun();
            self::assertSame([404, 400], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('UI request rejected.', $process->getErrorOutput());
            foreach (['ADDRESS_MARKER', 'QUERY_MARKER', 'PARAMETER_MARKER', 'REFERRER_MARKER', 'index.example'] as $marker) {
                self::assertStringNotContainsString($marker, $process->getErrorOutput());
            }
        } finally {
            $project->remove();
        }
    }

    /** @return array{HttpKernel,Logger,resource} */
    private function host(RuntimeException $serverError, bool $brokenLayout = false): array
    {
        $stack = new RequestStack();
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);
        $logger = new Logger(LogLevel::DEBUG, $stream, requestStack: $stack, debug: true);
        $routes = new RouteCollection();
        $routes->add('tidkula_search', new Route('/search/', ['_controller' => static function (Request $request): Response {
            (new QueryParameters(new Settings()))->parse($request, ['q']);
            return new Response('Unexpected accepted request.');
        }]));
        $routes->add('server_failure', new Route('/server/', ['_controller' => static function () use ($serverError): never {
            throw $serverError;
        }]));
        $dispatcher = new EventDispatcher();
        // The application container disables the router's optional request trace.
        $dispatcher->addSubscriber(new RouterListener(new UrlMatcher($routes, new RequestContext()), $stack));
        $dispatcher->addSubscriber(new ErrorListener(null, $logger));
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturn('Public failure');
        $twig = new Environment(new ArrayLoader(['error.html.twig' => $brokenLayout ? '{% RENDER_MARKER %}' : '{{ message }}']));
        $dispatcher->addSubscriber(new PublicErrors($logger, $twig, $translator, new LocaleListener($stack), new LocaleAwareListener([], $stack)));
        return [new HttpKernel($dispatcher, new ControllerResolver(), $stack, new ArgumentResolver()), $logger, $stream];
    }
}

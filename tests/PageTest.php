<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Settings;
use App\Controller\PageController;
use App\Http\QueryParameters;
use App\Tests\Support\UiTestCase;
use Psr\Log\LoggerInterface;
use Tidkula\Core\Api\Browse\BrowseApi;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class PageTest extends UiTestCase
{
    public function testEveryPageAndOldRoutes(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        foreach (['/', '/search/', '/browse/', '/collections/', '/collections/calendars/', '/collections/schedules/', '/collections/programmes/',
            '/entries/', '/entries/events/', '/entries/sessions/', '/publishers/', '/sources/', '/about/', '/imprint/',
            '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/dome'),
            '/publisher/?id=' . rawurlencode('https://publisher.example/date')] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            self::assertCount(1, self::nodes('//header'));
            self::assertCount(1, self::nodes('//footer'));
        }
        foreach (['/publication'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('GET', '/sources');
        self::assertResponseStatusCodeSame(301);
        self::assertStringEndsWith('/sources/', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testMissingImprintLogsAWarningAndConfiguredOperatorHtmlIsRenderedAsIs(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('Operator imprint file is not available.');
        $browse = self::getContainer()->get(BrowseApi::class);
        self::assertInstanceOf(BrowseApi::class, $browse);
        $controller = new PageController(new Settings(), $logger, new QueryParameters(new Settings()));
        $controller->setContainer(self::getContainer());
        self::getContainer()->set(PageController::class, $controller);
        $client->request('GET', '/imprint/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Imprint not available.', self::nodes('//main')->text());
        file_put_contents($this->directory . '-imprint.html', '<address>Operator contact</address>');
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->disableReboot();
        try {
            self::getContainer()->set(Settings::class, new Settings(imprintFile: $this->directory . '-imprint.html'));
            $client->request('GET', '/imprint/');
            self::assertResponseIsSuccessful();
            self::assertCount(1, self::nodes('//address'));
        } finally {
            unlink($this->directory . '-imprint.html');
        }
    }

    public function testErrorsUseLayoutAndRenderingFailureHasAPlainFallback(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/unknown');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, self::nodes('//footer'));
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $twig->setLoader(new ArrayLoader(['search/index.html.twig' => '{{ private_function() }}']));
        $client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        self::assertSame('temporarily unavailable', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
    }
}

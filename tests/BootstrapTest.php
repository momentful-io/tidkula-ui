<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;

final class BootstrapTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private string $directory;
    private mixed $previousServerPath;
    private mixed $previousEnvPath;
    private mixed $exceptionHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exceptionHandler = get_exception_handler();
        $this->directory = sys_get_temp_dir() . '/tidkula-ui-' . bin2hex(random_bytes(8));
        $this->previousServerPath = $_SERVER['TIDKULA_DATABASE_PATH'] ?? null;
        $this->previousEnvPath = $_ENV['TIDKULA_DATABASE_PATH'] ?? null;
        $_SERVER['TIDKULA_DATABASE_PATH'] = $_ENV['TIDKULA_DATABASE_PATH'] = $this->directory . '/index.sqlite';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->exceptionHandler !== get_exception_handler()) {
            restore_exception_handler();
        }
        if (null === $this->previousServerPath) {
            unset($_SERVER['TIDKULA_DATABASE_PATH']);
        } else {
            $_SERVER['TIDKULA_DATABASE_PATH'] = $this->previousServerPath;
        }
        if (null === $this->previousEnvPath) {
            unset($_ENV['TIDKULA_DATABASE_PATH']);
        } else {
            $_ENV['TIDKULA_DATABASE_PATH'] = $this->previousEnvPath;
        }
        (new Filesystem())->remove($this->directory);
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function testTheHostRendersAnEmptySearchWithAnInjectedClock(): void
    {
        $clock = self::mockTime('2026-12-06T12:00:00Z');
        self::assertInstanceOf(MockClock::class, $clock);
        $client = self::createClient();
        $client->disableReboot();
        $container = self::getContainer();
        $setup = $container->get(DatabaseSetup::class);
        self::assertInstanceOf(DatabaseSetup::class, $setup);
        $setup->install('https://index.example/date');

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $body = $client->getResponse()->getContent();
        self::assertIsString($body);
        self::assertStringContainsString('search-form', $body);
        self::assertStringContainsString('Tidkula', $body);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        $clock->modify('+1 day');
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $body = $client->getResponse()->getContent();
        self::assertIsString($body);
        self::assertStringContainsString('Tidkula', $body);
        $database = $container->get(Database::class);
        self::assertInstanceOf(Database::class, $database);
        self::assertSame(0, (int) $database->connection()->fetchOne('SELECT COUNT(*) FROM tidkula_publication'));
        self::assertSame(0, (int) $database->connection()->fetchOne('SELECT last_change FROM tidkula_feed_state'));
    }

    public function testRequestsBeforeSetupDoNotCreateTheIndexOrAdvertiseDateCapabilities(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $body = $client->getResponse()->getContent();
        self::assertIsString($body);
        self::assertStringContainsString('search-form', $body);
        self::assertFileDoesNotExist($this->directory . '/index.sqlite');

        $client->request('POST', '/');
        self::assertResponseStatusCodeSame(405);
        $client->request('POST', '/date/submission');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/date/service');
        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json; charset=utf-8');
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        self::assertStringNotContainsString('profiles', (string) $client->getResponse()->getContent());
        self::assertFileDoesNotExist($this->directory . '/index.sqlite');
    }

    /** @return iterable<string,array{?string,string}> */
    public static function sourceUrls(): iterable
    {
        yield 'bundled default' => [null, 'https://github.com/momentful-io/tidkula-ui'];
        yield 'deployment override' => ['https://source.example/ui/tree/v0.0.1?view=source&tag=example', 'https://source.example/ui/tree/v0.0.1?view=source&tag=example'];
    }

    #[DataProvider('sourceUrls')]
    public function testThePageUsesRelativeAssetsAndOffersItsConfiguredSourceUnderASubpath(?string $configuredUrl, string $expectedUrl): void
    {
        $url = $configuredUrl ?? (new Dotenv())->parse((string) file_get_contents(__DIR__ . '/../.env'))['TIDKULA_SOURCE_URL'];
        $previousServer = $_SERVER['TIDKULA_SOURCE_URL'] ?? null;
        $previousEnv = $_ENV['TIDKULA_SOURCE_URL'] ?? null;
        $_SERVER['TIDKULA_SOURCE_URL'] = $_ENV['TIDKULA_SOURCE_URL'] = $url;
        try {
            $client = self::createClient();
            $setup = self::getContainer()->get(DatabaseSetup::class);
            self::assertInstanceOf(DatabaseSetup::class, $setup);
            $setup->install('https://index.example/date');
            $client->request('GET', '/tidkula/', server: [
                'SCRIPT_NAME' => '/tidkula/index.php',
                'SCRIPT_FILENAME' => dirname(__DIR__) . '/public/index.php',
                'PHP_SELF' => '/tidkula/index.php',
            ]);
            self::assertResponseIsSuccessful();
            $body = $client->getResponse()->getContent();
            self::assertIsString($body);
            self::assertStringContainsString('href="/tidkula/assets/app.css"', $body);
            self::assertStringContainsString('href="/tidkula/favicon.svg"', $body);
            self::assertSame('/tidkula/assets/fonts/roboto-latin.woff2', $client->getCrawler()->filterXPath('//head/link[@rel="preload"]')->attr('href'));
            self::assertCount(1, $client->getCrawler()->filterXPath('//head/link[@rel="stylesheet"]/preceding-sibling::link[@rel="preload" and @as="font" and @type="font/woff2" and @crossorigin]'));
            self::assertSame(['About', 'Source', 'Imprint'], $client->getCrawler()->filterXPath('//footer/a')->each(static fn(Crawler $node): string => $node->text()));
            self::assertSame('https://tidkula.org/', $client->getCrawler()->filterXPath('//nav[@id="navigation"]/a[normalize-space(.)="Project"]')->attr('href'));
            self::assertCount(0, $client->getCrawler()->filterXPath('//nav[@id="navigation"]/a[normalize-space(.)="Source"]'));
            self::assertCount(1, $client->getCrawler()->filterXPath('//nav[@id="navigation"]/a[normalize-space(.)="Project"]//svg'));
            self::assertStringContainsString('href="' . htmlspecialchars($expectedUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"', $body);
            self::assertSame($expectedUrl, $client->getCrawler()->filterXPath('//footer/a[normalize-space(.)="Source"]')->attr('href'));

        } finally {
            self::ensureKernelShutdown();
            if (null === $previousServer) {
                unset($_SERVER['TIDKULA_SOURCE_URL']);
            } else {
                $_SERVER['TIDKULA_SOURCE_URL'] = $previousServer;
            }
            if (null === $previousEnv) {
                unset($_ENV['TIDKULA_SOURCE_URL']);
            } else {
                $_ENV['TIDKULA_SOURCE_URL'] = $previousEnv;
            }
        }
    }
}

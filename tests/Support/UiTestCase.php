<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests\Support;

use App\Development\DevFixturesCommand;
use App\Development\FixtureTransport;
use App\Development\SampleData;
use App\Kernel;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Sync\Projection;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceService;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository as PublicationStore;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

abstract class UiTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    protected string $directory;
    private mixed $previousServer;
    private mixed $previousEnv;
    private mixed $handler;
    protected MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handler = get_exception_handler();
        $this->directory = sys_get_temp_dir() . '/tidkula-ui-search-' . bin2hex(random_bytes(6));
        $this->previousServer = $_SERVER['TIDKULA_DATABASE_PATH'] ?? null;
        $this->previousEnv = $_ENV['TIDKULA_DATABASE_PATH'] ?? null;
        $_SERVER['TIDKULA_DATABASE_PATH'] = $_ENV['TIDKULA_DATABASE_PATH'] = $this->directory . '/index.sqlite';
        $clock = self::mockTime('2026-12-06T12:00:00Z');
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->handler !== get_exception_handler()) {
            restore_exception_handler();
        }
        if (null === $this->previousServer) {
            unset($_SERVER['TIDKULA_DATABASE_PATH']);
        } else {
            $_SERVER['TIDKULA_DATABASE_PATH'] = $this->previousServer;
        }
        if (null === $this->previousEnv) {
            unset($_ENV['TIDKULA_DATABASE_PATH']);
        } else {
            $_ENV['TIDKULA_DATABASE_PATH'] = $this->previousEnv;
        }
        (new Filesystem())->remove($this->directory);
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected static function nodes(string $xpath): Crawler
    {
        $client = self::getClient();
        self::assertNotNull($client);

        return $client->getCrawler()->filterXPath($xpath);
    }

    protected function loadSample(): void
    {
        $setup = new DatabaseSetup($this->database());
        $setup->install('https://index.example/date');
        $transport = new FixtureTransport(new MockHttpClient(), new SampleData($this->clock));
        $repository = new SourceRepository($this->database(), new PublicationStore($this->database()));
        $http = new BoundedHttpClient($transport);
        $documents = new Documents(new WireValidator());
        $sources = new Sources($repository, $http, $documents, $this->clock);
        $sync = new SourceSync($repository, $sources, new Projection(), $documents, $http, $this->clock);
        $api = new SourceService($sources, $sync, $repository);
        $feed = self::getContainer()->get(FeedApi::class);
        self::assertInstanceOf(FeedApi::class, $feed);
        $command = new DevFixturesCommand($api, $feed, $transport);
        self::assertSame(0, (new CommandTester($command))->execute([]));
    }

    protected function database(): Database
    {
        $db = self::getContainer()->get(Database::class);
        self::assertInstanceOf(Database::class, $db);

        return $db;
    }

    /** @param list<stdClass> $publications */
    protected function ingest(array $publications): void
    {
        $validator = new WireValidator();
        $store = new PublicationStore($this->database());
        $feed = 'https://publisher.example/date/feeds/c90fd936-2ac0-42e5-b01d-b790c5cfa631';
        $this->clock->modify('+1 hour');
        $modified = (int) $this->clock->now()->format('Uu');
        $items = [];
        foreach ($publications as $index => $p) {
            $items[] = (object) ['state' => 'updated', 'kind' => 'date-publication', 'id' => $p->id,
                'modified' => $modified + $index, 'data' => $p];
        }
        $next = $feed . '?afterChangeNumber=' . ($modified + count($items) - 1);
        $body = json_encode(['license' => 'https://license.example/terms', 'items' => $items, 'next' => $next], JSON_THROW_ON_ERROR);
        $http = new BoundedHttpClient(new MockHttpClient(fn(string $method, string $url): MockResponse
            => new MockResponse(
                $url === 'https://publisher.example/date/service' ? json_encode((new SampleData($this->clock))->descriptor(), JSON_THROW_ON_ERROR) : ($url === $next ? json_encode(['license' => 'https://license.example/terms',
                    'next' => $next, 'items' => []], JSON_THROW_ON_ERROR) : $body),
                ['response_headers' => ['Content-Type: ' . (str_ends_with($url, '/service') ? 'application/ld+json' : 'application/json')]],
            )));
        $sources = new Sources(new SourceRepository($this->database(), $store), $http, new Documents($validator), $this->clock);
        $sync = new SourceSync(new SourceRepository($this->database(), $store), $sources, new Projection(), new Documents($validator), $http, $this->clock);
        $result = $sync->run($sources->all()[0]->id);
        self::assertSame('ok', $result->outcome->value, $result->error . ' ' . $result->diagnostics->detail);
    }

    protected function publication(string $name): stdClass
    {
        return (object) ['@context' => WireValidator::BASE . 'context/0.0.1', 'type' => 'Publication',
            'id' => 'https://publisher.example/date/publications/ui-' . $name,
            'publisher' => 'https://publisher.example/date', 'revision' => 1, 'updated' => '2026-12-06T12:00:00Z',
            'status' => 'active', 'record' => (object) ['structure' => 'entry',
                'contentTypes' => ['https://schema.org/Event'], 'name' => 'Example ' . $name,
                'summary' => 'Plain summary', 'defaultLanguage' => 'de', 'url' => 'https://original.example/page',
                'representations' => [(object) ['href' => 'https://schedule.example/schedule.json',
                    'mediaType' => 'application/json', 'scope' => 'occurrence']],
                'eventAttendanceMode' => 'https://schema.org/MixedEventAttendanceMode',
                'location' => (object) ['name' => (object) ['en' => 'Hall'], 'address' => (object) [
                    'addressLocality' => 'Tokyo', 'addressRegion' => '東京都', 'addressCountry' => 'JP']],
                'virtualLocation' => (object) ['type' => 'VirtualLocation', 'url' => 'https://stream.example/info#join',
                    'name' => 'Public participation']]];
    }

    protected function assertNoOperatorDetails(string $body): void
    {
        foreach (['tidkula_core', 'tidkula:', '/tmp/', '/home/', 'SELECT ', 'SQLite', 'WAL', 'N12', 'N13', 'N23', 'write access', 'setup'] as $private) {
            self::assertStringNotContainsString($private, $body);
        }
    }
}

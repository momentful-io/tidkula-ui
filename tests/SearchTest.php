<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Settings;
use App\Tests\Support\UiTestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;

final class SearchTest extends UiTestCase
{
    public function testEmptySearchNeverCallsCoreAndSearchChoicesFailureDoesNotHideTheForm(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $api = $this->createMock(BrowseApi::class);
        $api->expects(self::never())->method('page');
        $api->method('publishers')->willThrowException(new IndexUnavailable('private detail'));
        self::getContainer()->set(BrowseApi::class, $api);
        foreach (['/', '/search/'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertCount(1, self::nodes('//form[@class="search-form"]'));
            self::assertStringNotContainsString('private detail', (string) $client->getResponse()->getContent());
        }
        self::assertFileDoesNotExist($this->directory . '/index.sqlite');
    }

    public function testNumberedPagesCapsAndEncodedIdentities(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        self::getContainer()->set(Settings::class, new Settings(searchPerPage: 1, searchMaxPages: 2, listPerPage: 2, listMaxPages: 2, publisherEntries: 2));
        $p = $this->publication('a%2Fb+literal');
        $p->record->name = 'Encoded identity';
        $this->ingest([$p]);
        $client->request('GET', '/search/?q=Festival');
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::nodes('//article'));
        $client->clickLink('Next');
        self::assertResponseIsSuccessful();
        self::assertCount(0, self::nodes('//a[@rel="next"]'));
        self::assertCount(1, self::nodes('//*[@aria-current="page"]'));
        $client->request('GET', '/search/?q=Festival&page=3');
        self::assertResponseStatusCodeSame(400);
        $client->request('GET', '/search/?q=Encoded');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('%252F', (string) self::nodes('//article/h2/a')->attr('href'));
        $client->clickLink('Encoded identity');
        self::assertResponseIsSuccessful();
        self::assertSame('Encoded identity', self::nodes('//h1')->text());
    }

    public function testInvalidParametersAreFixed400AndUnreleasedRoutesAre404(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        foreach (['/search/?q=a&q=b','/search/?q[]=x','/search/?theme=dark','/search/?lang=de','/search/?structure=entry',
            '/search/?from=2026-02-30','/search/?from=2026-12-20&to=2026-12-01','/search/?type=unknown','/search/?page=0',
            '/search/?page=51','/search/?publisher=http://bad.example','/search/?location=' . str_repeat('a', 513),
            '/detail/','/detail/?id=x','/publisher/','/collections/?sort=x','/collections/?sort=chronological','/publishers/?sort=date','/publishers/?sort=chronological','/entries/?page=101','/sources/?q=x'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(400);
            self::assertCount(1, self::nodes('//h1[contains(.,"Bad Request")]'));
            $this->assertNoOperatorDetails((string) $client->getResponse()->getContent());
        }
        $client->request('GET', '/collections/events/');
        self::assertResponseStatusCodeSame(404);
    }

    public function testReadsAreReadOnlyAndNeverFetchResultLinks(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        self::getContainer()->set('tidkula_core.transport', new MockHttpClient(static function (): never {
            throw new RuntimeException('Unexpected network I/O');
        }));
        $db = $this->database()->connection();
        $before = $db->fetchOne('SELECT total_changes()');
        $db->executeStatement('PRAGMA query_only=ON');
        foreach (['/search/?q=Festival','/collections/','/entries/','/publishers/','/sources/','/publisher/?id=' . rawurlencode('https://publisher.example/date'),'/detail/?id=' . rawurlencode('https://publisher.example/date/publications/schedule'),'/date/service','/date/search'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
        self::assertSame($before, $db->fetchOne('SELECT total_changes()'));
        $db->executeStatement('PRAGMA query_only=OFF');
    }

    public function testBudgetAndGoneErrorsKeepPublicMessagesAndStatus(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $api = $this->createMock(BrowseApi::class);
        $api->method('page')->willReturnCallback(static function (BrowseRequest $request): never {
            if ($request->q === 'gone') {
                throw new InvalidQuery('private cursor detail', 410);
            }
            throw new WorkBudgetExceeded();
        });
        self::getContainer()->set(BrowseApi::class, $api);
        foreach (['budget' => 503,'gone' => 410] as $q => $status) {
            $client->request('GET', '/search/?q=' . $q);
            self::assertResponseStatusCodeSame($status);
            self::assertCount(1, self::nodes('//footer'));
            self::assertStringNotContainsString('private cursor detail', (string) $client->getResponse()->getContent());
            self::assertResponseNotHasHeader('Retry-After');
        }
    }

    public function testPermissionFailureIsPrivateAndDateSearchKeepsItsOwnParameters(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        foreach (['entry' => 6,'collection' => 3] as $structure => $count) {
            $client->request('GET', '/date/search?structure=' . $structure);
            self::assertResponseIsSuccessful();
            $wire = json_decode((string) $client->getResponse()->getContent());
            self::assertCount($count, $wire->items);
        }
        $path = $this->directory . '/index.sqlite';
        chmod($path, 0400);
        clearstatcache();
        try {
            foreach (['/search/?q=Festival','/sources/','/collections/'] as $url) {
                $client->request('GET', $url);
                self::assertResponseStatusCodeSame(503);
                $this->assertNoOperatorDetails((string) $client->getResponse()->getContent());
            }
        } finally {
            chmod($path, 0600);
            clearstatcache();
        }
    }
}

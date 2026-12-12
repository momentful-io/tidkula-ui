<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Tests\Support\UiTestCase;

final class PublisherTest extends UiTestCase
{
    public function testBrowserLanguagesAndSourceNamesAreEscaped(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/sources/', server: ['HTTP_ACCEPT_LANGUAGE' => 'de-DE']);
        self::assertResponseIsSuccessful();
        self::assertSame('Kulturkuppel Olympus Mons (fiktives Beispiel)', self::nodes('//article/h2')->text());
        self::assertSame('de', self::nodes('//article/h2/span')->attr('lang'));
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/dome'), server: ['HTTP_ACCEPT_LANGUAGE' => 'fr,en;q=0.8']);
        self::assertResponseIsSuccessful();
        self::assertSame('Events at Olympus Mons Arts Dome', self::nodes('//article/h1')->text());
        self::assertSame('en', self::nodes('//article/h1/span')->attr('lang'));
    }

    public function testPublisherFilterRetainsNamelessAndUnlistedSelections(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $this->database()->connection()->executeStatement('UPDATE tidkula_source SET publisher_name=NULL');
        foreach (['https://publisher.example/date' => 'publisher.example', 'https://unknown.example/date' => 'unknown.example'] as $publisher => $label) {
            $client->request('GET', '/search/?publisher=' . rawurlencode($publisher));
            self::assertResponseIsSuccessful();
            self::assertSame($label, self::nodes('//button[@data-dialog="filter-publisher"]')->text());
            self::assertStringContainsString('active', (string) self::nodes('//button[@data-dialog="filter-publisher"]')->attr('class'));
            self::assertSame($publisher, self::nodes('//select[@name="publisher"]/option[@selected]')->attr('value'));
        }
        self::assertCount(1, self::nodes('//head/script[@src="/assets/theme.js" and not(@defer) and not(@async)]'));
        self::assertStringContainsString("classList.add('has-js')", (string) file_get_contents(__DIR__ . '/../public/assets/theme.js'));
    }
}

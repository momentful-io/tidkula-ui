<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Tests\Support\UiTestCase;
use DateTimeImmutable;
use Symfony\Component\DomCrawler\Crawler;

final class DirectoryTest extends UiTestCase
{
    public function testSchedulesAndParticipantStartedProgrammesHaveSeparateDirectoriesAndSearches(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/browse/');
        self::assertResponseIsSuccessful();
        self::assertSame(['Calendars', 'Events', 'Schedules', 'Sessions', 'Programmes', 'Publishers'], self::nodes('//main//h2')->each(static fn(Crawler $node): string => $node->text()));
        self::assertStringContainsString('Discover the event calendars of venues, clubs and organisations.', self::nodes('//main')->text());
        foreach (['schedules' => 'Two Moons Festival schedule', 'programmes' => 'Low-gravity yoga for beginners'] as $slug => $name) {
            foreach (['/collections/' . $slug . '/', '/search/?type=' . $slug] as $path) {
                $client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertStringContainsString($name, self::nodes('//main')->text());
                self::assertStringNotContainsString('schedules' === $slug ? 'Low-gravity yoga for beginners' : 'Two Moons Festival schedule', self::nodes('//main')->text());
            }
        }
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/yoga'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Programme', self::nodes('//p[@class="record-category"]')->text());
        self::assertCount(0, self::nodes('//span[@class="record-time"]'));
    }

    public function testFiltersOrderingPublisherAndExcludedSessions(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/search/?type=events');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Two Moons Festival', self::nodes('//article/h2')->first()->text());
        $client->request('GET', '/search/?type=events');
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::nodes('//article[@class="search-result"]'));
        $client->request('GET', '/search/?location=MARS');
        self::assertResponseIsSuccessful();
        self::assertCount(7, self::nodes('//article[@class="search-result"]'));
        $client->request('GET', '/search/?type=events&from=2026-12-27&to=2026-12-27');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/publisher/?id=' . rawurlencode('https://publisher.example/date'));
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, self::nodes('//a[@href="https://publisher.example/"]')->count());
        self::assertStringContainsString('Last completed sync', self::nodes('//main')->text());
        $client->clickLink('All collections');
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::nodes('//ul[@class="directory-list"]/li'));
        $client->request('GET', '/entries/events/');
        self::assertResponseIsSuccessful();
        self::assertCount(2, self::nodes('//ul[@class="directory-list"]/li'));
    }

    public function testListDatesUseThePublisherZoneAndRemainOutsideLinks(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $p = $this->publication('late-night');
        $p->record->name = 'Late-night start';
        $p->record->time = (object) ['kind' => 'start', 'start' => '2027-01-01T16:30:00-08:00', 'timezone' => 'America/Los_Angeles'];
        $instant = $this->publication('instant');
        $instant->record->name = 'Instant moment';
        $instant->record->time = (object) ['kind' => 'instant', 'at' => '2027-01-02T00:30:00Z'];
        $this->ingest([$p, $instant]);
        $client->request('GET', '/entries/events/');
        self::assertResponseIsSuccessful();
        $row = self::nodes('//li[a/span="Late-night start"]');
        self::assertSame('Late-night start (2027-01-01)', $row->text());
        self::assertSame('Instant moment (2027-01-02)', self::nodes('//li[a/span="Instant moment"]')->text());
        self::assertCount(0, $row->filterXPath('.//a//time'));
        $machineTime = $row->filterXPath('.//time')->attr('datetime');
        self::assertIsString($machineTime);
        self::assertSame((new DateTimeImmutable('2027-01-02T00:30:00Z'))->getTimestamp(), (new DateTimeImmutable($machineTime))->getTimestamp());
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/dome'));
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::nodes('//section[@class="contents"]//time'));
        self::assertStringContainsString('Two Moons Festival (2026-12-27)', self::nodes('//section[@class="contents"]')->text());
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/schedule'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Opening concert in low gravity (2026-12-27 10:30)', self::nodes('//section[@class="contents"]')->text());
        self::assertStringContainsString('Blue sunset concert (2026-12-29 17:00)', self::nodes('//section[@class="contents"]')->text());
        self::assertCount(0, self::nodes('//section[@class="contents"]//li[a/span="Workshop: Growing potatoes in regolith"]//time'));
    }

    public function testUnknownCategoryPathsAre404ButUnknownSearchTypesAre400(): void
    {
        $client = self::createClient();
        foreach (['/collections/unknown/', '/entries/unknown/'] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $client->request('GET', '/search/?type=unknown');
        self::assertResponseStatusCodeSame(400);
    }
}

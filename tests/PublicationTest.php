<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Tests\Support\UiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Tidkula\Core\Api\Publication\ConcreteTime;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Search\SearchRequest;
use Twig\Environment;

final class PublicationTest extends UiTestCase
{
    public function testTimeNotationTableAndInclusiveMachineDates(): void
    {
        self::createClient();
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $template = $twig->createTemplate("{% import 'macros.html.twig' as m %}{{ m.time(time, status) }}");
        $cases = [
            [new ConcreteTime(TimeKind::Date, '2027-01-01', '2027-01-02'), null, '2027-01-01 (all day)'],
            [new ConcreteTime(TimeKind::Date, '2027-01-01', '2027-01-04'), null, '2027-01-01 – 2027-01-03 (all day)'],
            [new ConcreteTime(TimeKind::Interval, '2027-01-01T10:30:00Z', '2027-01-01T11:30:00Z'), null, '2027-01-01 10:30 – 11:30 UTC'],
            [new ConcreteTime(TimeKind::Interval, '2027-01-01T22:00:00Z', '2027-01-02T02:00:00Z'), null, '2027-01-01 22:00 – 2027-01-02 02:00 UTC'],
            [new ConcreteTime(TimeKind::Start, '2027-01-03T17:00:00Z'), null, '2027-01-03 17:00 UTC (end unknown)'],
            [new ConcreteTime(TimeKind::Date, '2027-05-01', '2027-05-04'), 'https://schema.org/EventCancelled', '2027-05-01 – 2027-05-03 (all day, cancelled)'],
            [null, 'https://schema.org/EventCancelled', '(cancelled)'],
            [null, 'urn:unknown:Status', ''],
        ];
        foreach ($cases as [$time, $status, $expected]) {
            $html = $template->render(['time' => $time, 'status' => $status]);
            self::assertSame($expected, trim(strip_tags($html)));
            $crawler = new Crawler('<div>' . $html . '</div>');
            self::assertCount(0, $crawler->filterXPath('//time[not(@datetime)]'));
        }
        $range = new Crawler($template->render(['time' => $cases[1][0], 'status' => null]));
        self::assertSame('2027-01-03', $range->filterXPath('//time')->last()->attr('datetime'));
    }

    public function testDetailFactsInformationOrderAndCoordinateOnlyPlaces(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $p = $this->publication('facts');
        $p->record->eventStatus = 'https://schema.org/EventCancelled';
        $p->record->time = (object) ['kind' => 'date', 'start' => '2027-05-01', 'end' => '2027-05-04', 'timezone' => 'UTC'];
        $p->record->location = (object) ['name' => 'Town Hall', 'address' => (object) ['streetAddress' => 'Example Street 1', 'postalCode' => '00123', 'addressLocality' => 'Berlin', 'addressCountry' => 'DE'], 'geo' => (object) ['latitude' => 0, 'longitude' => 0]];
        $p->record->representations[0]->mediaType = 'text/calendar';
        $p->record->representations[0]->language = 'en';
        $p->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf', 'target' => 'https://publisher.example/date/publications/schedule']];
        $p->record->keywords = ['One'];
        $p->record->license = 'https://license.example/terms';
        $p->record->media = [(object) ['role' => 'icon', 'url' => 'https://image.example/icon.svg', 'mediaType' => 'image/svg+xml']];
        $child = $this->publication('facts-child');
        $child->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf', 'target' => $p->id]];
        $this->ingest([$p, $child]);
        $client->request('GET', '/detail/?id=' . rawurlencode($p->id));
        self::assertResponseIsSuccessful();
        self::assertSame('Event', self::nodes('//p[@class="record-category"]')->text());
        $facts = self::nodes('//ul[@class="publication-facts"]/li')->each(static fn(Crawler $node): string => $node->text());
        self::assertStringStartsWith('When: 2027-05-01 – 2027-05-03 (all day)', $facts[0]);
        self::assertSame('Status: Cancelled', $facts[1]);
        self::assertSame('Where: Town Hall, Example Street 1, 00123 Berlin, DE (OpenStreetMap)', $facts[2]);
        self::assertSame('Online: Public participation', $facts[3]);
        self::assertSame('Attendance: Hybrid', $facts[4]);
        self::assertCount(5, $facts);
        self::assertSame(['When:', 'Status:', 'Where:', 'Online:', 'Attendance:'], self::nodes('//ul[@class="publication-facts"]/li/strong')->each(static fn(Crawler $node): string => $node->text()));
        self::assertSame('By Olympus Mons Arts Dome (fictional example)', self::nodes('//article/h1/following-sibling::*[1][self::p[@class="publication-publisher"]]')->text());
        self::assertCount(1, self::nodes('//p[@class="publication-publisher"]/a'));
        self::assertCount(2, self::nodes('//article/hr'));
        self::assertCount(1, self::nodes('//ul[@class="publication-facts"]/preceding-sibling::*[1][self::hr]'));
        self::assertCount(1, self::nodes('//ul[@class="publication-facts"]/following-sibling::*[1][self::hr]'));
        self::assertCount(0, self::nodes('//article/a[@href="https://publisher.example/"] | //article//a[@href="https://publisher.example/"]'));
        self::assertSame('https://original.example/page', self::nodes('//ul[@class="more-information"]/li/a')->text());
        self::assertStringContainsString('iCalendar (en)', self::nodes('//article')->text());
        self::assertStringContainsString('Two Moons Festival schedule (Schedule)', self::nodes('//article')->text());
        self::assertSame(['More information', 'Representations', 'Part of', 'Keywords', 'Images', 'Contents'], self::nodes('//article//h2')->each(static fn(Crawler $node): string => $node->text()));
        self::assertSame('metadata-license', self::nodes('//article/*[last()]')->attr('class'));
        foreach (self::nodes('//main//a')->each(static fn(Crawler $node): string => $node->text(null, false)) as $label) {
            self::assertSame(trim($label), $label);
        }
        $geo = $this->publication('geo-only');
        $geo->record->location = (object) ['geo' => (object) ['latitude' => 0, 'longitude' => 0]];
        $this->ingest([$geo]);
        $client->request('GET', '/detail/?id=' . rawurlencode($geo->id));
        self::assertResponseIsSuccessful();
        self::assertSame('Where: (OpenStreetMap)', self::nodes('//li[@class="location"]')->text());
    }

    public function testFactlessCalendarHasPublisherButNoFactsOrRules(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/dome'));
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::nodes('//p[@class="publication-publisher"]/a'));
        self::assertCount(0, self::nodes('//ul[@class="publication-facts"] | //article/hr'));
        $unknown = $this->publication('factless');
        unset($unknown->record->eventAttendanceMode, $unknown->record->virtualLocation, $unknown->record->location);
        $unknown->record->eventStatus = 'urn:unknown:Status';
        $this->ingest([$unknown]);
        $client->request('GET', '/detail/?id=' . rawurlencode($unknown->id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::nodes('//p[@class="publication-publisher"]/a'));
        self::assertCount(0, self::nodes('//ul[@class="publication-facts"] | //article/hr'));
    }

    public function testAttendanceLabelsAreBoldAndValuesAreTranslatedSeparately(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        foreach (['OfflineEventAttendanceMode' => 'Vor Ort', 'OnlineEventAttendanceMode' => 'Online', 'MixedEventAttendanceMode' => 'Hybrid'] as $mode => $value) {
            $p = $this->publication('attendance-' . $mode);
            $p->record->eventAttendanceMode = 'https://schema.org/' . $mode;
            if ('OfflineEventAttendanceMode' === $mode) {
                unset($p->record->virtualLocation);
            } elseif ('OnlineEventAttendanceMode' === $mode) {
                unset($p->record->location);
            }
            $this->ingest([$p]);
            $client->request('GET', '/detail/?id=' . rawurlencode($p->id), server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
            self::assertResponseIsSuccessful();
            $fact = self::nodes('//ul[@class="publication-facts"]/li[strong="Teilnahme:"]');
            self::assertSame('Teilnahme: ' . $value, $fact->text());
            self::assertCount(1, $fact->filterXPath('.//strong'));
            self::assertCount(0, $fact->filterXPath('.//strong/*'));
        }
    }

    public function testTranslatedTypeNamesAppearOnceInSearchDetailAndParentLists(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $parent = $this->publication('parent');
        $parent->record->contentTypes = ['https://schema.org/Event', 'https://momentful.io/date/vocab#Event'];
        $child = $this->publication('child');
        $child->record->contentTypes = $parent->record->contentTypes;
        $child->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf', 'target' => $parent->id]];
        $this->ingest([$parent, $child]);
        $client->request('GET', '/search/?q=Example%20child');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Event ·', self::nodes('//p[@class="result-meta"]')->text());
        self::assertStringNotContainsString('Event · Event', self::nodes('//main')->text());
        $client->request('GET', '/detail/?id=' . rawurlencode($child->id));
        self::assertResponseIsSuccessful();
        self::assertSame('Event', self::nodes('//p[@class="record-category"]')->text());
        self::assertStringNotContainsString('Event · Event', self::nodes('//main')->text());
        self::assertSame('Example parent (Event)', self::nodes('//article/ul[li/a/span="Example parent"]')->text());
    }

    public function testLoadingTheSampleAgainAdvancesDatesAndRevisionsThroughSync(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $search = self::getContainer()->get(SearchApi::class);
        self::assertInstanceOf(SearchApi::class, $search);
        $query = SearchRequest::parse('id=' . rawurlencode('https://publisher.example/date/publications/festival'));
        $before = $search->query($query)->items[0];
        $this->clock->modify('+40 days');
        $this->loadSample();
        $after = $search->query($query)->items[0];
        self::assertGreaterThan($before->revision, $after->revision);
        self::assertNotSame($before->record?->time?->start, $after->record?->time?->start);
        self::assertCount(9, $search->query(SearchRequest::parse(''))->items);
    }

    /** @return iterable<array{string,?string}> */
    public static function statuses(): iterable
    {
        yield ['EventCancelled', 'Cancelled'];
        yield ['EventPostponed', 'Postponed'];
        yield ['EventRescheduled', 'Rescheduled'];
        yield ['EventMovedOnline', 'Moved online'];
        yield ['EventScheduled', null];
        yield ['Unknown', null];
    }

    #[DataProvider('statuses')]
    public function testEventStatusAppearsInDetailSearchAndNameOnlyLists(string $status, ?string $label): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $p = $this->publication('status');
        $p->record->eventStatus = 'https://schema.org/' . $status;
        $p->record->time = (object) ['kind' => 'start', 'start' => '2027-06-01T10:00:00Z'];
        $this->ingest([$p]);
        foreach (['/detail/?id=' . rawurlencode($p->id), '/search/?q=Example%20status', '/entries/events/'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $container = str_starts_with($url, '/entries/') ? self::nodes('//li[a/span="Example status"]') : self::nodes('//article');
            self::assertCount(1, $container);
            $words = $container->filterXPath('.//span[@class="event-status"]');
            self::assertCount(null === $label ? 0 : 1, $words);
            if (null !== $label) {
                self::assertSame(str_starts_with($url, '/detail/') ? $label : mb_strtolower($label), $words->text());
            }
            self::assertStringNotContainsString('https://schema.org/' . $status, $container->text());
        }
        if ('EventCancelled' === $status) {
            $client->request('GET', '/detail/?id=' . rawurlencode($p->id), server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
            self::assertSame('Abgesagt', self::nodes('//span[@class="event-status"]')->text());
        }
    }

    public function testCalendarToSessionPathIncludesPastContentsAndVisibleParentNames(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/dome'));
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::nodes('//section[@class="contents"]//li'));
        $client->clickLink('Two Moons Festival');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Part of', self::nodes('//main')->text());
        $client->clickLink('Two Moons Festival schedule');
        self::assertResponseIsSuccessful();
        self::assertCount(3, self::nodes('//section[@class="contents"]//li'));
        $client->clickLink('Workshop: Growing potatoes in regolith');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Two Moons Festival schedule', self::nodes('//article')->text());
        self::assertStringNotContainsString('Original revision', self::nodes('//article')->text());
        self::assertCount(0, self::nodes('//a[contains(.,"Browse related")]'));
    }

    public function testSafeRenderingPreservesAttendanceOriginalImageAndLicenseLinks(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $p = $this->publication('xss');
        $p->record->name = '<script>alert(1)</script>';
        $p->record->summary = (object) ['und' => '<img src=x onerror=alert(1)>'];
        $p->record->keywords = ['<b>keyword</b>'];
        $p->record->license = 'urn:license:example';
        $p->record->media = [(object) ['role' => 'icon','url' => 'https://image.example/icon.png','mediaType' => 'image/png','alt' => '<img src=x>']];
        $p->record->location->geo = (object) ['latitude' => 0,'longitude' => 0];
        $p->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf','target' => 'https://unknown.example/parent']];
        $this->ingest([$p]);
        $client->request('GET', '/detail/?id=' . rawurlencode($p->id));
        self::assertResponseIsSuccessful();
        self::assertSame($p->record->name, self::nodes('//h1')->text());
        self::assertSame('', self::nodes('//h1/span')->attr('lang'));
        self::assertCount(0, self::nodes('//article//script | //article//img | //article//b'));
        self::assertStringContainsString('Hybrid', self::nodes('//article')->text());
        self::assertStringContainsString('Tokyo', self::nodes('//article')->text());
        foreach (['https://stream.example/info#join','https://original.example/page','https://schedule.example/schedule.json','https://image.example/icon.png'] as $url) {
            self::assertGreaterThan(0, self::nodes('//article//a[@href="' . $url . '"]')->count());
        }
        self::assertCount(0, self::nodes('//a[@href="urn:license:example"]'));
        self::assertStringNotContainsString('Part of', self::nodes('//article')->text());
        self::assertGreaterThan(0, self::nodes('//a[contains(@href,"openstreetmap.org")]')->count());
        $client->request('GET', '/search/?q=' . rawurlencode('<script>'));
        self::assertResponseIsSuccessful();
        self::assertCount(0, self::nodes('//article//script | //article//img'));
    }

    public function testDescriptionsKeepPublisherLineBreaksWithoutTemplatePadding(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $p = $this->publication('multiline');
        $p->record->summary = "First line\nSecond line\n\nFourth line";
        $this->ingest([$p]);
        $client->request('GET', '/detail/?id=' . rawurlencode($p->id));
        self::assertResponseIsSuccessful();
        self::assertSame($p->record->summary, self::nodes('//p[@class="description"]')->text(null, false));
    }

    public function testExpiryWithdrawalAndHiddenParentsNeverLeak(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $this->clock->modify('2027-06-01T00:00:00Z');
        foreach (['book-fair','unknown'] as $name) {
            $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/' . $name));
            self::assertResponseStatusCodeSame(404);
        }
        $withdrawn = $this->publication('withdrawn');
        unset($withdrawn->record);
        $withdrawn->status = 'withdrawn';
        $this->ingest([$withdrawn]);
        $client->request('GET', '/detail/?id=' . rawurlencode($withdrawn->id));
        self::assertResponseStatusCodeSame(404);
        $db = $this->database()->connection();
        $db->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-01-01T00:00:00Z' WHERE publication_uri LIKE '%schedule'");
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/workshop'));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Part of', self::nodes('//article')->text());
    }

    public function testDetailContentsStayChronologicalAfterTheProgrammeEnds(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $this->clock->modify('2027-01-02T00:00:00Z');
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/schedule'));
        self::assertResponseIsSuccessful();
        self::assertSame(['Opening concert in low gravity', 'Blue sunset concert', 'Workshop: Growing potatoes in regolith'], self::nodes('//section[@class="contents"]//li/a')->each(static fn(Crawler $node): string => $node->text()));
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/opening'));
        self::assertResponseIsSuccessful();
        self::assertSame('Session', self::nodes('//p[@class="record-category"]')->text());
        self::assertStringNotContainsString('Events ·', self::nodes('//p[@class="record-category"]')->text());
        self::assertSame('Session', self::nodes('//p[@class="record-category"]')->text());
        self::assertStringNotContainsString('Sessions ·', self::nodes('//p[@class="record-category"]')->text());
    }
}

<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Development\FixtureTransport;
use App\Development\SampleData;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Domain\Protocol\WireValidator;

final class FixtureTransportTest extends TestCase
{
    public function testFictionalSampleDatesAndRevisionsAdvanceAcrossTheSeasons(): void
    {
        $clock = new MockClock('2026-12-06T12:00:00Z');
        $validator = new WireValidator();
        $previous = null;
        foreach (['2026-12-06T12:00:00Z', '2027-03-10T12:00:00Z', '2027-10-10T12:00:00Z'] as $now) {
            $clock->modify($now);
            $data = new SampleData($clock);
            $publications = $data->publications();
            self::assertCount(9, $publications);
            foreach ($publications as $p) {
                $validator->validate(json_encode($p, JSON_THROW_ON_ERROR));
                self::assertArrayHasKey('de', $p['record']['name']);
                self::assertStringEndsWith('Fictional example.', $p['record']['summary']['en']);
                self::assertStringEndsWith('Fiktives Beispiel.', $p['record']['summary']['de']);
                if (isset($p['record']['time'])) {
                    self::assertSame('UTC', $p['record']['time']['timezone']);
                }
                if (isset($p['record']['location'])) {
                    self::assertSame('Mars', $p['record']['location']['address']['addressRegion']);
                    self::assertArrayNotHasKey('addressCountry', $p['record']['location']['address']);
                    self::assertArrayNotHasKey('geo', $p['record']['location']);
                }
                self::assertDoesNotMatchRegularExpression('/[0-9]{4}/', $p['record']['name']['en']);
            }
            self::assertStringContainsString('fictional example', $data->descriptor()['name']['en']);
            self::assertStringContainsString('fiktives Beispiel', $data->descriptor()['name']['de']);
            self::assertSame('Olympus Mons', $publications[1]['record']['location']['address']['addressLocality']);
            self::assertSame('Valles Marineris', $publications[7]['record']['location']['address']['addressLocality']);
            self::assertSame(['en' => 'The Space Bar', 'de' => 'Die Space Bar'], $publications[7]['record']['location']['name']);
            self::assertSame('https://schema.org/EventCancelled', $publications[2]['record']['eventStatus']);
            self::assertLessThan($clock->now()->format('Y-m-d'), $publications[3]['record']['time']['end']);
            self::assertGreaterThan($clock->now()->format('Y-m-d'), $publications[1]['record']['time']['start']);
            $first = $data->page(SampleData::FEED);
            $second = $data->page($first['next']);
            $third = $data->page($second['next']);
            $tail = $data->page($third['next']);
            self::assertCount(4, $first['items']);
            self::assertCount(4, $second['items']);
            self::assertSame([], $tail['items']);
            self::assertCount(1, $third['items']);
            self::assertSame($third['next'], $tail['next']);
            self::assertContains('https://momentful.io/date/vocab#Event', $publications[1]['record']['contentTypes']);
            self::assertContains('https://momentful.io/date/vocab#Schedule', $publications[4]['record']['contentTypes']);
            self::assertSame('Two Moons Festival schedule', $publications[4]['record']['name']['en']);
            self::assertSame('Low-gravity yoga for beginners', $publications[8]['record']['name']['en']);
            self::assertSame('Yoga in geringer Schwerkraft für Anfänger', $publications[8]['record']['name']['de']);
            self::assertContains('https://momentful.io/date/vocab#Programme', $publications[8]['record']['contentTypes']);
            self::assertArrayNotHasKey('time', $publications[8]['record']);
            if (null !== $previous) {
                self::assertGreaterThan($previous[0]['revision'], $publications[0]['revision']);
                self::assertGreaterThan($previous[1]['items'][0]['modified'], $first['items'][0]['modified']);
                self::assertNotSame($previous[0]['record']['time'], $publications[1]['record']['time']);
            }
            $previous = [$publications[1], $first];
        }
    }

    public function testOnlyTheEnabledFixtureScopeUsesLocalBytesAndNormalRequestsDelegate(): void
    {
        $requests = [];
        $inner = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = [$method, $url];
            return new MockResponse('normal protected client');
        });
        $data = new SampleData(new MockClock('2026-12-06T12:00:00Z'));
        $transport = new FixtureTransport($inner, $data);
        $uri = 'https://publisher.example/date/service';
        self::assertSame('normal protected client', $transport->request('GET', $uri)->getContent());
        $transport->enable(true);
        $local = $transport->request('GET', $uri)->getContent();
        self::assertSame(json_encode($data->descriptor(), JSON_THROW_ON_ERROR), $local);
        self::assertCount(1, $requests);
        try {
            $transport->request('GET', 'https://unknown.example/outside');
            self::fail('An enabled fixture scope must reject every non-allowlisted request.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('allowlist', $error->getMessage());
        }
        $transport->enable(false);
        self::assertSame('normal protected client', $transport->request('GET', $uri)->getContent());
        self::assertCount(2, $requests);
    }
}

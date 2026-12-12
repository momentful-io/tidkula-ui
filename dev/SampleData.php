<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Development;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;

/**
 * Local, fictional publisher used only by the development command and its tests.
 *
 * @phpstan-type SampleTime array{kind:'date',day:int,days:int}|array{kind:'interval',day:int,start:string,end:string}|array{kind:'start',day:int,start:string}
 * @phpstan-type SamplePublication array{slug:string,structure:'collection'|'entry',type:string,partOf?:string,location?:string,time?:SampleTime,cancelled?:bool,expiresDay?:int,name:array<string,string>,summary:array<string,string>}
 * @phpstan-type SampleContent array{publisher:array{name:array<string,string>},locations:array<string,array{name:array<string,string>,locality:string,region:string}>,publications:list<SamplePublication>}
 */
final readonly class SampleData
{
    public const PUBLISHER = 'https://publisher.example/date';
    public const FEED = self::PUBLISHER . '/feeds/c90fd936-2ac0-42e5-b01d-b790c5cfa631';
    private DateTimeImmutable $now;
    private int $revision;
    /** @var SampleContent */
    private array $content;

    public function __construct(ClockInterface $clock)
    {
        $this->now = $clock->now()->setTimezone(new DateTimeZone('UTC'));
        $this->revision = (int) $this->now->format('Uu');
        $json = file_get_contents(__DIR__ . '/sample-data.json');
        if (false === $json) {
            throw new RuntimeException('Cannot read the development sample data.');
        }
        /** @var SampleContent $content */
        $content = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->content = $content;
    }

    /** @return array<string,mixed> */
    public function descriptor(): array
    {
        return ['@context' => 'https://momentful.io/date/context/0.0.1', 'type' => 'Service',
            'id' => self::PUBLISHER, 'protocolVersion' => '0.0.1',
            'name' => $this->content['publisher']['name'],
            'url' => 'https://publisher.example/', 'roles' => ['publisher'],
            'profiles' => ['https://momentful.io/date/profiles/core/0.0.1', 'https://momentful.io/date/profiles/rpde/0.0.1'],
            'feeds' => [['id' => self::FEED, 'url' => self::FEED, 'epoch' => 'c90fd936-2ac0-42e5-b01d-b790c5cfa631',
                'profile' => 'https://momentful.io/date/profiles/rpde/0.0.1', 'minCursor' => 0, 'pollInterval' => 1]]];
    }

    /** @return list<array<string,mixed>> */
    public function publications(): array
    {
        $publications = [];
        foreach ($this->content['publications'] as $definition) {
            $slug = $definition['slug'];
            $structure = $definition['structure'];
            $record = ['structure' => $structure,
                'contentTypes' => ['collection' === $structure ? 'https://schema.org/Collection' : 'https://schema.org/Event'],
                'name' => $definition['name'], 'defaultLanguage' => 'en',
                'summary' => $definition['summary'],
                'url' => 'https://publisher.example/' . $slug,
                'representations' => [['href' => 'https://publisher.example/' . $slug . '.ics',
                    'mediaType' => 'text/calendar', 'scope' => 'collection' === $structure ? 'collection' : 'occurrence']],
                'license' => 'https://creativecommons.org/publicdomain/zero/1.0/'];
            $record['contentTypes'][] = 'https://momentful.io/date/vocab#' . $definition['type'];
            if (isset($definition['time'])) {
                $record['time'] = $this->time($definition['time']);
            }
            if (isset($definition['partOf'])) {
                $record['relations'] = [['predicate' => 'https://schema.org/isPartOf', 'target' => self::PUBLISHER . '/publications/' . $definition['partOf']]];
            }
            if (isset($definition['location'])) {
                $location = $this->content['locations'][$definition['location']];
                $record['location'] = ['name' => $location['name'],
                    'address' => ['addressLocality' => $location['locality'], 'addressRegion' => $location['region']]];
            }
            if ($definition['cancelled'] ?? false) {
                $record['eventStatus'] = 'https://schema.org/EventCancelled';
            }
            $publication = ['@context' => 'https://momentful.io/date/context/0.0.1', 'type' => 'Publication',
                'id' => self::PUBLISHER . '/publications/' . $slug, 'publisher' => self::PUBLISHER,
                'revision' => $this->revision, 'updated' => $this->now->format('Y-m-d\TH:i:s\Z'),
                'status' => 'active', 'record' => $record];
            if (isset($definition['expiresDay'])) {
                $publication['expires'] = $this->day($definition['expiresDay'])->format('Y-m-d\TH:i:s\Z');
            }
            $publications[] = $publication;
        }
        return $publications;
    }

    private function day(int $days): DateTimeImmutable
    {
        return $this->now->setTime(0, 0)->modify($days . ' days');
    }

    /**
     * @param SampleTime $definition
     * @return array<string,string>
     */
    private function time(array $definition): array
    {
        $day = $this->day($definition['day']);
        if ('date' === $definition['kind']) {
            return ['kind' => 'date', 'start' => $day->format('Y-m-d'),
                'end' => $day->modify($definition['days'] . ' days')->format('Y-m-d'), 'timezone' => 'UTC'];
        }
        $time = ['kind' => $definition['kind'], 'start' => $day->modify($definition['start'])->format('Y-m-d\TH:i:sP')];
        if ('interval' === $definition['kind']) {
            $time['end'] = $day->modify($definition['end'])->format('Y-m-d\TH:i:sP');
        }
        $time['timezone'] = 'UTC';
        return $time;
    }

    /** @return array{items:list<array<string,mixed>>,next:string,license:string} */
    public function page(string $uri): array
    {
        $query = [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $after = (int) ($query['afterChangeNumber'] ?? 0);
        $items = [];
        foreach ($this->publications() as $index => $publication) {
            $modified = $this->revision + $index;
            if ($modified > $after && count($items) < 4) {
                $items[] = ['id' => $publication['id'], 'kind' => 'date-publication', 'modified' => $modified,
                    'state' => 'updated', 'data' => $publication];
            }
        }
        return ['items' => $items, 'next' => [] === $items ? $uri : self::FEED . '?afterChangeNumber=' . end($items)['modified'],
            'license' => 'https://creativecommons.org/publicdomain/zero/1.0/'];
    }
}

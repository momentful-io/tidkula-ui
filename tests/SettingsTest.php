<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Category;
use App\Configuration\Settings;
use App\Configuration\TidkulaUiExtension;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Publication\Structure;

final class SettingsTest extends TestCase
{
    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalid(): iterable
    {
        foreach (['searchPerPage' => 0,'searchMaxPages' => 0,'listPerPage' => 0,'listMaxPages' => 0,'descriptionLength' => 0,'pastAfterDays' => -1,'publisherEntries' => 0] as $key => $value) {
            yield $key => [[$key => $value]];
        }
        yield 'oversize search' => [['searchPerPage' => 101]];
        yield 'oversize summary' => [['descriptionLength' => 2001]];
        yield 'oversize publisher preview' => [['publisherEntries' => 251]];
        yield 'overflow capacity' => [['listPerPage' => PHP_INT_MAX,'listMaxPages' => 2]];
        yield 'bad zone' => [['timezone' => 'Not/AZone']];
        yield 'leapseconds file' => [['timezone' => 'leapseconds']];
        yield 'tzdata file' => [['timezone' => 'tzdata.zi']];
        yield 'null byte zone' => [['timezone' => "UTC\0"]];
        yield 'relative imprint' => [['imprintFile' => 'private.html']];
    }
    /** @param array<string,mixed> $options */
    #[DataProvider('invalid')]
    public function testSettingsRejectInvalidBounds(array $options): void
    {
        try {
            new Settings(...$options);
            self::fail('Invalid setting accepted.');
        } catch (InvalidArgumentException|InvalidQuery $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
    public function testCategoriesHaveUniqueSlugsAndUriLabels(): void
    {
        $definition = ['slug' => 'calendars','label' => 'Calendars','description' => 'Browse calendars.','structure' => 'collection','type' => 'https://example.test/Calendar'];
        $settings = new Settings(categories: [$definition]);
        self::assertSame('Calendars', $settings->typeLabel($definition['type']));
        self::assertSame('Calendar', (new Settings(categories: [$definition + ['singularLabel' => 'Calendar']]))->typeLabel($definition['type']));
        self::assertSame('Unknown', $settings->typeLabel('urn:example:Unknown'));
        self::assertSame('calendars', $settings->category('calendars')?->slug);
        self::assertNull($settings->category('missing'));
        $this->expectException(InvalidArgumentException::class);
        new Settings(categories: [$definition,$definition]);
    }
    public function testOneCategoryMustMatchStructureTypesAndExclusions(): void
    {
        $settings = new Settings(categories: [
            ['slug' => 'events', 'label' => 'Events', 'description' => 'Events.', 'structure' => 'entry', 'type' => 'urn:Event', 'singularLabel' => 'Custom event', 'excluded' => ['urn:Session']],
            ['slug' => 'sessions', 'label' => 'Sessions', 'description' => 'Sessions.', 'structure' => 'entry', 'type' => 'urn:Session', 'singularLabel' => 'Custom session'],
            ['slug' => 'courses', 'label' => 'Courses', 'description' => 'Courses.', 'structure' => 'collection', 'type' => 'urn:Course', 'singularLabel' => 'Custom course'],
        ]);
        self::assertSame('Custom event', $settings->categoryLabel(Structure::Entry, ['urn:Event', 'urn:Event']));
        self::assertSame('Custom session', $settings->categoryLabel(Structure::Entry, ['urn:Event', 'urn:Session']));
        self::assertSame('Custom course', $settings->categoryLabel(Structure::Collection, ['urn:Course']));
        self::assertSame('publication.structure.entry', $settings->categoryLabel(Structure::Entry, ['urn:Unknown']));
        self::assertSame('publication.structure.collection', $settings->categoryLabel(Structure::Collection, ['urn:Event']));
        $overlap = new Settings(categories: [
            ['slug' => 'one', 'label' => 'One', 'description' => 'One.', 'structure' => 'entry', 'type' => 'urn:Shared'],
            ['slug' => 'two', 'label' => 'Two', 'description' => 'Two.', 'structure' => 'entry', 'type' => 'urn:Shared'],
        ]);
        self::assertSame('publication.structure.entry', $overlap->categoryLabel(Structure::Entry, ['urn:Shared']));
    }

    public function testAnExplicitSingularLabelMustNotBeEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Category('events', 'Events', 'Browse events.', 'entry', 'https://schema.org/Event', singularLabel: '  ');
    }
    public function testInvalidCategorySlugsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Category('../unsafe', 'Label', 'Description', 'entry', 'https://example.test/Type');
    }

    public function testConfigurationReachesSettingsAndKeepsConstructorDefaults(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        (new TidkulaUiExtension())->load([['timezone' => 'Europe/Berlin', 'search_per_page' => 7]], $container);
        $container->compile();
        $settings = $container->get(Settings::class);
        self::assertInstanceOf(Settings::class, $settings);
        self::assertSame('Europe/Berlin', $settings->timezone);
        self::assertSame(7, $settings->searchPerPage);
        self::assertSame(100, $settings->listPerPage);
    }

    public function testUnknownConfigurationSuggestsTheCorrectSetting(): void
    {
        try {
            (new TidkulaUiExtension())->load([['search_per_pge' => 7]], new ContainerBuilder());
            self::fail('An unknown setting was accepted.');
        } catch (InvalidConfigurationException $error) {
            self::assertStringContainsString('Unrecognized option', $error->getMessage());
            self::assertStringContainsString('Did you mean "search_per_page"?', $error->getMessage());
        }
    }
}

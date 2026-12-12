<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Twig\Display;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Tidkula\Core\Api\Publication\Text;

final class DisplayTest extends TestCase
{
    public function testLanguageSelectionPreservesExplicitTagsAndNeverLabelsPlainStrings(): void
    {
        $display = new Display(new Translator('en'));
        self::assertSame(['value' => 'Plain', 'language' => null], $display->text(new Text('Plain'), 'de', 'de'));
        $map = new Text(null, ['en' => 'English', 'de' => 'Deutsch', 'de-at' => 'Österreich', 'und' => 'Unknown']);
        self::assertSame(['value' => 'Österreich', 'language' => 'de-at'], $display->text($map, 'de-at', 'en'));
        self::assertSame(['value' => 'Deutsch', 'language' => 'de'], $display->text($map, 'de-ch', 'en'));
        self::assertSame(['value' => 'English', 'language' => 'en'], $display->text($map, 'fr', 'en'));
        self::assertSame(['value' => 'Unknown', 'language' => 'und'], $display->text($map, 'fr'));
        self::assertSame(['value' => 'Deutsch', 'language' => 'de'], $display->text(new Text(null, ['en' => 'English',
            'de' => 'Deutsch']), 'fr'));
    }

    public function testCatalogueDatePatternsPreserveNumericDatesZonesAndGregorianYears(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../translations/messages.en.yaml', 'en');
        $display = new Display($translator);
        self::assertSame('2026-09-01 12:00', $display->date('2026-09-01T10:00:00Z', 'date.timestamp', 'Europe/Berlin'));
        self::assertSame('1500-09-01 12:00', $display->date('1500-09-01T12:00:00Z', 'date.timestamp'));
        self::assertSame('0001-01-01', $display->date('0001-01-01', 'date.civil'));
    }

    /** @return iterable<string,array{string,string}> */
    public static function publisherTimezones(): iterable
    {
        $known = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
        foreach (['America/Coyhaique', 'America/Vancouver', 'America/Asuncion'] as $zone) {
            if (!in_array($zone, $known, true)) {
                continue;
            }
            foreach (['2027-01-15T18:00:00Z', '2027-07-01T10:00:00Z'] as $instant) {
                yield $zone . ' ' . $instant => [$zone, $instant];
            }
        }
    }

    #[DataProvider('publisherTimezones')]
    public function testPublisherLocalTimeUsesPhpRulesIndependentlyOfIcu(string $zone, string $value): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../translations/messages.en.yaml', 'en');
        $display = new Display($translator);
        $instant = new DateTimeImmutable($value);
        $expected = $instant->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i');
        self::assertSame($expected, $display->date($value, 'date.timestamp', $zone));
        self::assertSame($expected, $display->date($instant, 'date.timestamp', $zone));
    }

    public function testIntervalEndAbbreviationUsesThePublisherCivilDay(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../translations/messages.en.yaml', 'en');
        $display = new Display($translator);
        self::assertSame('2027-01-02 00:30', $display->intervalEnd('2027-01-01T23:30:00-08:00', '2027-01-02T00:30:00-08:00', 'America/Los_Angeles'));
        self::assertSame('23:30', $display->intervalEnd('2027-01-02T00:30:00+09:00', '2027-01-02T23:30:00+09:00', 'Asia/Tokyo'));
        self::assertSame('02:15', $display->intervalEnd('2027-10-31T02:45:00+02:00', '2027-10-31T02:15:00+01:00', 'Europe/Berlin'));
    }

    public function testOnlyPublicHttpsLinkSpellingIsRenderedAndFragmentsAreKept(): void
    {
        $display = new Display(new Translator('en'));
        self::assertSame('https://outside.example/info#join', $display->https('https://outside.example/info#join'));
        foreach (['javascript:alert(1)', 'data:text/html,test', 'http://example.test/',
            'https://user:password@example.test/', "https://example.test/\n"] as $url) {
            self::assertNull($display->https($url));
        }
    }
    public function testExcerptsKeepTheirConfiguredUnicodeLengthIncludingTheEllipsis(): void
    {
        $display = new Display(new Translator('en'));
        $text = str_repeat('ä', 161);
        self::assertSame(str_repeat('ä', 159) . '…', $display->excerpt($text, 160));
        self::assertSame($text, $display->excerpt($text, 161));
        self::assertSame('…', $display->excerpt($text, 1));
    }
}

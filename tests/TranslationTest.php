<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Settings;
use App\EventSubscriber\PublicErrors;
use App\Tests\Support\UiTestCase;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\LocaleAwareListener;
use Symfony\Component\HttpKernel\EventListener\LocaleListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Twig\Environment;

final class TranslationTest extends UiTestCase
{
    public function testAcceptLanguageSelectsInterfaceDatesAndErrorsWhileEnglishFillsMissingMessages(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $german = ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,en;q=0.8'];
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/opening'), server: $german);
        self::assertResponseIsSuccessful();
        self::assertSame('de', self::nodes('//html')->attr('lang'));
        self::assertStringContainsString('Suchen', self::nodes('//nav[@id="navigation"]')->text());
        self::assertStringContainsString('Browse', self::nodes('//nav[@id="navigation"]')->text());
        self::assertSame('Eröffnungskonzert in geringer Schwerkraft', self::nodes('//h1')->text());
        self::assertSame('de', self::nodes('//h1/span')->attr('lang'));
        self::assertStringContainsString('2026-12-27 10:30', self::nodes('//span[@class="record-time"]')->text());
        self::assertStringContainsString('Sitzung', self::nodes('//p[@class="record-category"]')->text());
        self::assertStringContainsString('Weitere Informationen', self::nodes('//article')->text());
        self::assertSame('Bestätigen', json_decode(self::nodes('//script[@id="ui-messages"]')->text(), true, 512, JSON_THROW_ON_ERROR)['ok']);
        self::assertSame('Leeren', json_decode(self::nodes('//script[@id="ui-messages"]')->text(), true, 512, JSON_THROW_ON_ERROR)['clear']);
        $client->request('GET', '/detail/?id=' . rawurlencode('https://publisher.example/date/publications/schedule'), server: $german);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('2026-12-27', self::nodes('//span[@class="record-time"]')->text());
        self::assertSame('2026-12-27', self::nodes('//span[@class="record-time"]/time')->first()->attr('datetime'));
        $client->request('GET', '/unknown', server: $german);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('de', self::nodes('//html')->attr('lang'));
        self::assertSame('Nicht gefunden', self::nodes('//h1')->text());
        self::assertStringContainsString('Return to Tidkula', self::nodes('//main')->text());
        $client->request('GET', '/search/', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertSame('en', self::nodes('//html')->attr('lang'));
        self::assertSame('Search – Tidkula', self::nodes('//title')->text());
    }

    public function testCoreErrorsUsePublicCodesAndNeverOperatorOrPublicDetailMessages(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $api = $this->createMock(BrowseApi::class);
        $api->method('page')->willReturnOnConsecutiveCalls(
            self::throwException(new WorkBudgetExceeded()),
            self::throwException(new CoreException('PRIVATE_OPERATOR', status: 400, problem: 'invalid-request', publicDetail: 'PRIVATE_DETAIL')),
        );
        self::getContainer()->set(BrowseApi::class, $api);
        foreach (['Suche eingrenzen' => 503, 'Bad Request' => 400] as $message => $status) {
            $client->request('GET', '/search/?q=example', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
            self::assertResponseStatusCodeSame($status);
            self::assertSame($message, self::nodes('//h1')->text());
            self::assertStringNotContainsString('PRIVATE_', (string) $client->getResponse()->getContent());
        }
    }

    public function testSearchAndDetailRenderEveryPhpSupportedPublisherZone(): void
    {
        $zones = array_values(array_intersect(['America/Coyhaique', 'America/Vancouver', 'America/Asuncion'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC)));
        if ([] === $zones) {
            self::markTestSkipped('The host PHP knows none of the regression zones.');
        }
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        $publications = [];
        $expected = [];
        foreach ($zones as $index => $zone) {
            $instant = new DateTimeImmutable('America/Vancouver' === $zone ? '2027-01-15T18:00:00Z' : '2027-07-01T10:00:00Z');
            $local = $instant->setTimezone(new DateTimeZone($zone));
            $p = $this->publication('zone-' . $index);
            $p->record->name = 'Timezone regression ' . $index;
            $p->record->time = (object) ['kind' => 'start', 'start' => $local->format('Y-m-d\TH:i:sP'), 'timezone' => $zone];
            $publications[] = $p;
            $expected[$p->record->name] = $local->format('Y-m-d H:i') . ' ' . $zone . ' (end unknown)';
        }
        $this->ingest($publications);
        $client->request('GET', '/search/?q=Timezone', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertCount(count($publications), self::nodes('//article[@class="search-result"]'));
        foreach ($expected as $name => $time) {
            self::assertSame($time, self::nodes('//article[h2/a/span="' . $name . '"]//span[@class="record-time"]')->text());
        }
        foreach ($publications as $p) {
            $client->request('GET', '/detail/?id=' . rawurlencode($p->id));
            self::assertResponseIsSuccessful();
            self::assertSame($expected[$p->record->name], self::nodes('//span[@class="record-time"]')->text());
        }
    }

    /** @return iterable<array{int}> */
    public static function unexpectedClientStatuses(): iterable
    {
        yield [403];
        yield [418];
    }

    #[DataProvider('unexpectedClientStatuses')]
    public function testOtherClientErrorsUseTheGenericCatalogueMessage(int $status): void
    {
        $client = self::createClient();
        $api = $this->createMock(BrowseApi::class);
        $api->method('page')->willThrowException(new CoreException('PRIVATE_OPERATOR', status: $status, publicDetail: 'PRIVATE_DETAIL'));
        self::getContainer()->set(BrowseApi::class, $api);
        $client->request('GET', '/search/?q=example');
        self::assertResponseStatusCodeSame($status);
        self::assertSame('Request failed', self::nodes('//h1')->text());
        self::assertStringNotContainsString('PRIVATE_', (string) $client->getResponse()->getContent());
    }

    /** @return iterable<string,array{CoreException,int,string}> */
    public static function errorFallbacks(): iterable
    {
        yield 'budget' => [new WorkBudgetExceeded(), 503, 'narrow the query'];
        yield 'other client error' => [new CoreException('PRIVATE_OPERATOR', status: 418), 418, 'Request failed'];
    }

    #[DataProvider('errorFallbacks')]
    public function testTranslationFailureKeepsThePlainEnglishFallback(CoreException $error, int $status, string $body): void
    {
        $client = self::createClient();
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects(self::once())->method('trans')->willThrowException(new RuntimeException('PRIVATE_TRANSLATION_FAILURE'));
        $stack = new RequestStack();
        $subscriber = new PublicErrors(new NullLogger(), $twig, $translator, new LocaleListener($stack), new LocaleAwareListener([], $stack));
        $request = Request::create('/search/');
        $request->setLocale('de');
        $request->attributes->set('_vary_by_language', true);
        $event = new ExceptionEvent($client->getKernel(), $request, HttpKernelInterface::MAIN_REQUEST, $error);
        $subscriber->exception($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($body, $response->getContent());
        self::assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function testConfiguredCategoryTextAndWholeCaptionsMayStayLiteral(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->loadSample();
        self::getContainer()->set(Settings::class, new Settings(categories: [[
            'slug' => 'custom', 'label' => 'Mixed CAPS', 'description' => 'Plain category description.',
            'structure' => 'collection', 'type' => 'urn:custom:Type', 'singularLabel' => 'Custom type',
            'browseLabel' => 'Explore these records', 'emptyMessage' => 'Nothing has been supplied yet.',
        ]]));
        $client->request('GET', '/browse/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mixed CAPS', self::nodes('//main')->text());
        self::assertStringContainsString('Plain category description.', self::nodes('//main')->text());
        self::assertStringContainsString('Explore these records', self::nodes('//main')->text());
        $client->request('GET', '/collections/custom/');
        self::assertResponseIsSuccessful();
        self::assertSame('Mixed CAPS', self::nodes('//h1')->text());
        self::assertStringContainsString('Nothing has been supplied yet.', self::nodes('//main')->text());
    }
}

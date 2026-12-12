<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Twig;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;
use IntlGregorianCalendar;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tidkula\Core\Api\Publication\Text;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Display choices only: originals and content-language filters belong to Core. */
final class Display extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator, private readonly RequestStack $requests = new RequestStack()) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('display_text', $this->metadata(...)), new TwigFunction('https_url', $this->https(...)),
            new TwigFunction('query_url', $this->queryUrl(...)),
            new TwigFunction('excerpt', $this->excerpt(...)),
            new TwigFunction('ui_date', $this->date(...)),
            new TwigFunction('ui_interval_end', $this->intervalEnd(...)),
            new TwigFunction('url_host', static fn(string $url): string => parse_url($url, PHP_URL_HOST) ?: $url)];
    }

    public function date(DateTimeInterface|string $value, string $pattern, string $timezone = 'UTC'): string
    {
        $locale = $this->translator->getLocale();
        $zone = new DateTimeZone($timezone);
        $instant = is_string($value) ? new DateTimeImmutable($value, $zone) : DateTimeImmutable::createFromInterface($value);
        $local = $instant->setTimezone($zone);
        // PHP owns time-zone rules. ICU only formats the resulting wall time.
        $wallTime = new DateTimeImmutable($local->format('Y-m-d H:i:s.u'), new DateTimeZone('UTC'));
        $calendar = new IntlGregorianCalendar('UTC', $locale);
        // DATE values use the proleptic Gregorian calendar, including before 1582.
        $calendar->setGregorianChange(-PHP_FLOAT_MAX);
        $formatter = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', $calendar, $this->translator->trans($pattern));
        $formatted = $formatter->format($wallTime);
        if (false === $formatted) {
            throw new RuntimeException('Cannot format the interface date.');
        }
        return $formatted;
    }

    public function intervalEnd(string $start, string $end, string $timezone = 'UTC'): string
    {
        $zone = new DateTimeZone($timezone);
        $first = (new DateTimeImmutable($start))->setTimezone($zone);
        $last = (new DateTimeImmutable($end))->setTimezone($zone);
        return $first->format('Y-m-d') === $last->format('Y-m-d')
            ? $last->format('H:i') : $this->date($end, 'date.timestamp', $timezone);
    }

    /** @return array{value: string, language: ?string} */
    public function metadata(?Text $text, ?string $default = null): array
    {
        $languages = $this->requests->getCurrentRequest()?->getLanguages() ?? [];
        $requested = strtolower(str_replace('_', '-', implode(',', $languages)) ?: 'en');
        return $this->text($text, $requested, $default);
    }

    /** @param array<string, string> $parameters */
    public function queryUrl(string $path, array $parameters): string
    {
        return $path . ([] === $parameters ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
    }

    /** @return array{value: string, language: ?string} */
    public function text(?Text $text, string $requested = 'en', ?string $default = null): array
    {
        if (null !== $text?->value) {
            return ['value' => $text->value, 'language' => null];
        }
        $variants = $text->variants ?? [];
        $keys = array_keys($variants);
        sort($keys, SORT_STRING);
        $preferred = [];
        foreach (explode(',', $requested) as $candidate) {
            $preferred[] = $candidate;
            $preferred[] = explode('-', $candidate)[0];
        }
        foreach ([...$preferred, $default, 'und', ...$keys] as $language) {
            if (null !== $language && isset($variants[$language])) {
                return ['value' => $variants[$language], 'language' => (string) $language];
            }
        }

        return ['value' => '', 'language' => null];
    }

    public function excerpt(string $text, int $length): string
    {
        return mb_strlen($text, 'UTF-8') > $length ? mb_substr($text, 0, max(0, $length - 1), 'UTF-8') . '…' : $text;
    }

    public function https(?string $url): ?string
    {
        if (null === $url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);

        return is_array($parts) && 'https' === ($parts['scheme'] ?? null) && isset($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !preg_match('/[\x00-\x20\x7f\\\\]/', $url) ? $url : null;
    }
}

<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Development;

use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/** Development-only allowlist, enabled solely while the fixture command runs. */
final class FixtureTransport implements HttpClientInterface, ResetInterface
{
    private bool $enabled = false;
    private MockHttpClient $fixtures;
    public function __construct(private HttpClientInterface $inner, SampleData $data)
    {
        $this->fixtures = new MockHttpClient(static function (
            string $method,
            string $uri,
        ) use ($data): MockResponse {
            $descriptor = SampleData::PUBLISHER . '/service' === $uri;
            $feed = SampleData::FEED === $uri || preg_match('~\A' . preg_quote(SampleData::FEED, '~') . '\?afterChangeNumber=[0-9]+\z~D', $uri);
            if ('GET' !== $method || (!$descriptor && !$feed)) {
                throw new RuntimeException('URI is outside the local development fixture allowlist.');
            }
            $type = $descriptor ? 'application/ld+json' : 'application/json';
            $body = json_encode($descriptor ? $data->descriptor() : $data->page($uri), JSON_THROW_ON_ERROR);
            return new MockResponse($body, ['response_headers' => ['Content-Type: ' . $type]]);
        });
    }
    public function enable(bool $enabled): void
    {
        $this->enabled = $enabled;
    }
    /** @param array<string,mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return ($this->enabled ? $this->fixtures : $this->inner)->request($method, $url, $options);
    }
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return ($this->enabled ? $this->fixtures : $this->inner)->stream($responses, $timeout);
    }
    /** @param array<string,mixed> $options */
    public function withOptions(array $options): static
    {
        $copy = clone $this;
        $copy->inner = $this->inner->withOptions($options);
        $copy->fixtures = $this->fixtures->withOptions($options);
        return $copy;
    }
    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
        $this->fixtures->reset();
    }
}

<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Configuration;

use InvalidArgumentException;

final readonly class SourceCode
{
    public ?string $url;

    public function __construct(string $environment, string $url)
    {
        $url = trim($url);
        if ('' === $url) {
            if ('prod' === $environment) {
                throw new InvalidArgumentException(
                    'TIDKULA_SOURCE_URL is required in prod and must point to the deployed source code.',
                );
            }
            $this->url = null;

            return;
        }

        $parts = parse_url($url);
        if (is_array($parts) && isset($parts['scheme'])) {
            $url = strtolower($parts['scheme']) . substr($url, strlen($parts['scheme']));
        }
        if (false === $parts || !filter_var($url, FILTER_VALIDATE_URL)
            || 'https' !== strtolower($parts['scheme'] ?? '') || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('TIDKULA_SOURCE_URL must be an absolute HTTPS URL without credentials.');
        }

        $this->url = $url;
    }
}

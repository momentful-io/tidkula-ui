<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Configuration;

use InvalidArgumentException;

final readonly class Secret
{
    public function __construct(string $environment, string $secret)
    {
        if ('prod' === $environment && ('' === trim($secret) || 'tidkula-local-development-only' === $secret || mb_strlen($secret, 'UTF-8') < 32)) {
            throw new InvalidArgumentException('Set a private APP_SECRET before running in production.');
        }
    }
}

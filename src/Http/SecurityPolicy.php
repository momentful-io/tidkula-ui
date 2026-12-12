<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http;

use InvalidArgumentException;

/** Browser policy shared by normal responses and failures before container startup. */
final readonly class SecurityPolicy
{
    public const DEFAULT_CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; "
        . "font-src 'self'; img-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; "
        . "form-action 'self'; frame-ancestors 'none'";
    public const DEFAULT_HSTS_MAX_AGE_SECONDS = 31536000;

    public function __construct(
        public string $contentSecurityPolicy = self::DEFAULT_CONTENT_SECURITY_POLICY,
        public int $hstsMaxAgeSeconds = self::DEFAULT_HSTS_MAX_AGE_SECONDS,
    ) {
        if ($hstsMaxAgeSeconds < 0 || strlen($contentSecurityPolicy) > 8192
            || 1 !== preg_match('/\A[\x20-\x7e]+\z/D', $contentSecurityPolicy)) {
            throw new InvalidArgumentException('Invalid Tidkula UI response policy.');
        }
        $names = [];
        foreach (explode(';', $contentSecurityPolicy) as $directive) {
            $directive = trim($directive);
            if ('' === $directive) {
                continue;
            }
            if (1 !== preg_match('/\A([a-z][a-z0-9-]*)(?: +[\x21-\x3a\x3c-\x7e]+)*\z/iD', $directive, $matches)) {
                throw new InvalidArgumentException('Invalid Tidkula UI content security policy directive.');
            }
            $name = strtolower($matches[1]);
            if (isset($names[$name])) {
                throw new InvalidArgumentException('Content security policy directives must be unique.');
            }
            $names[$name] = true;
        }
        if ([] === $names) {
            throw new InvalidArgumentException('The content security policy must contain a directive.');
        }
    }

    /** @return array<string,string> */
    public function headers(bool $secure): array
    {
        $headers = [
            'Content-Security-Policy' => $this->contentSecurityPolicy,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];
        if ($secure && $this->hstsMaxAgeSeconds > 0) {
            $headers['Strict-Transport-Security'] = 'max-age=' . $this->hstsMaxAgeSeconds;
        }
        return $headers;
    }
}

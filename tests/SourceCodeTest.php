<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Secret;
use App\Configuration\SourceCode;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SourceCodeTest extends TestCase
{
    public function testProductionRejectsThePublicPlaceholderSecret(): void
    {
        new Secret('dev', 'tidkula-local-development-only');
        new Secret('prod', 'a-private-deployment-secret-at-least-32-characters');
        $this->expectException(InvalidArgumentException::class);
        new Secret('prod', 'tidkula-local-development-only');
    }
    public function testProductionRequiresSourceWhileDevelopmentCanRunWithoutARepositoryUrl(): void
    {
        self::assertNull((new SourceCode('dev', ''))->url);
        self::assertSame('https://source.example/ui', (new SourceCode('prod', 'https://source.example/ui'))->url);
        self::assertSame('https://source.example/UI?ref=Test', (new SourceCode('prod', 'HTTPS://source.example/UI?ref=Test'))->url);
        $this->expectException(InvalidArgumentException::class);
        new SourceCode('prod', '');
    }

    #[DataProvider('invalidUrls')]
    public function testAnInvalidSourceUrlIsRejectedInEveryEnvironment(string $environment, string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourceCode($environment, $url);
    }

    /** @return iterable<array{string, string}> */
    public static function invalidUrls(): iterable
    {
        foreach (['dev', 'prod'] as $environment) {
            foreach (['/source', 'http://source.example/ui', 'javascript:alert(1)', '//source.example/ui', 'https://user:password@source.example/ui'] as $url) {
                yield [$environment, $url];
            }
        }
    }
}

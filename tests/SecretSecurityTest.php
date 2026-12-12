<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Secret;
use App\Tests\Support\IsolatedProduction;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretSecurityTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalidProductionSecrets(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [str_repeat(' ', 64)];
        yield 'public placeholder' => ['tidkula-local-development-only'];
        yield '31 ASCII characters' => [str_repeat('s', 31)];
        yield '31 multibyte characters' => [str_repeat('é', 31)];
    }

    #[DataProvider('invalidProductionSecrets')]
    public function testProductionRejectsShortOrPublicSecretsWithThePrivateMessage(string $secret): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set a private APP_SECRET before running in production.');
        new Secret('prod', $secret);
    }

    public function testTheCharacterBoundaryAndDevelopmentBehaviorArePreserved(): void
    {
        new Secret('prod', str_repeat('s', 32));
        new Secret('prod', str_repeat('é', 32));
        new Secret('dev', 'short');
        new Secret('test', 'short');
        $this->addToAssertionCount(4);
    }

    public function testAShortSecretHasThePrivateProductionHttpFailure(): void
    {
        $script = <<<'PHP'
            ob_start();
            require $project . '/public/index.php';
            echo json_encode(['status' => http_response_code(), 'body' => ob_get_clean()], JSON_THROW_ON_ERROR);
            PHP;
        $secret = str_repeat('s', 31);
        $project = new IsolatedProduction();
        try {
            $process = $project->process($script, ['APP_SECRET' => $secret]);
            $process->mustRun();
            self::assertSame(['status' => 503, 'body' => 'temporarily unavailable'], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
            self::assertStringContainsString('Set a private APP_SECRET', $process->getErrorOutput());
            self::assertStringNotContainsString($secret, $process->getOutput() . $process->getErrorOutput());
        } finally {
            $project->remove();
        }
    }
}

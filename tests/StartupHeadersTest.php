<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Http\SecurityPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class StartupHeadersTest extends TestCase
{
    /** @return iterable<string,array{bool}> */
    public static function schemes(): iterable
    {
        yield 'HTTP' => [false];
        yield 'HTTPS' => [true];
    }

    #[DataProvider('schemes')]
    public function testFailureBeforeAutoloadUsesDefaultSafeHeaders(bool $secure): void
    {
        $project = sys_get_temp_dir() . '/tidkula-startup-headers-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$project . '/public', $project . '/config', $project . '/src/Http']);
        $files->copy(__DIR__ . '/../public/index.php', $project . '/public/index.php');
        $files->copy(__DIR__ . '/../src/Http/SecurityPolicy.php', $project . '/src/Http/SecurityPolicy.php');
        file_put_contents($project . '/config/bootstrap.php', '<?php throw new RuntimeException("Isolated startup failure");');
        $script = <<<'PHP'
            $_SERVER['HTTPS'] = $argv[2];
            ob_start();
            require $argv[1];
            // CLI omits transport headers; this is the exact map passed to header().
            echo json_encode(['status' => http_response_code(), 'body' => ob_get_clean(),
                'headers' => $startupHeaders ?? []], JSON_THROW_ON_ERROR);
            PHP;
        try {
            $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-r', $script, $project . '/public/index.php', $secure ? 'on' : 'off']);
            $process->mustRun();
            $expected = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store',
                'Content-Security-Policy' => SecurityPolicy::DEFAULT_CONTENT_SECURITY_POLICY,
                'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];
            if ($secure) {
                $expected['Strict-Transport-Security'] = 'max-age=31536000';
            }
            self::assertSame(
                ['status' => 503, 'body' => 'temporarily unavailable', 'headers' => $expected],
                json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR),
            );
            self::assertStringContainsString('Isolated startup failure', $process->getErrorOutput());
        } finally {
            $files->remove($project);
        }
    }
}

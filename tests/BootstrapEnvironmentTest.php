<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class BootstrapEnvironmentTest extends TestCase
{
    public function testTheDocumentedFixtureCommandBootsTheRealDevelopmentContainer(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-fixture-cli-' . bin2hex(random_bytes(6));
        $project = $directory . '/app';
        $files = new Filesystem();
        $files->mkdir($project . '/config');
        foreach (['src', 'dev', 'bin', 'templates', 'translations', 'config/packages'] as $name) {
            $files->mirror(__DIR__ . '/../' . $name, $project . '/' . $name);
        }
        foreach (['composer.json', '.env', 'config/bootstrap.php', 'config/bundles.php', 'config/services.yaml', 'config/services_dev.yaml', 'config/routes.yaml'] as $name) {
            $files->copy(__DIR__ . '/../' . $name, $project . '/' . $name);
        }
        $files->symlink(realpath(__DIR__ . '/../vendor') ?: __DIR__ . '/../vendor', $project . '/vendor');
        $script = <<<'PHP'
            $project = $argv[1];
            $loader = require $project . '/vendor/autoload.php';
            $classes = [];
            foreach (['src' => 'App\\', 'dev' => 'App\\Development\\'] as $folder => $prefix) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project . '/' . $folder)) as $file) {
                    if ($file->isFile() && 'php' === $file->getExtension()) {
                        $name = substr($file->getPathname(), strlen($project . '/' . $folder . '/'), -4);
                        $classes[$prefix . str_replace('/', '\\', $name)] = $file->getPathname();
                    }
                }
            }
            $loader->addClassMap($classes);
            if ((new App\Kernel('dev', true))->getProjectDir() !== $project) {
                throw new RuntimeException('The development child is not isolated.');
            }
            $_SERVER['argv'] = array_merge([$project . '/bin/console'], array_slice($argv, 2));
            require $project . '/bin/console';
            PHP;
        $environment = [
            'APP_ENV' => 'dev', 'APP_DEBUG' => '1', 'APP_SECRET' => 'fixture-cli-test',
            'TIDKULA_DATABASE_PATH' => $directory . '/index.sqlite',
        ];
        try {
            foreach ([['tidkula:setup', 'https://index.example/date'], ['tidkula:dev:fixtures']] as $arguments) {
                $process = new Process([PHP_BINARY, '-r', $script, $project, ...$arguments], env: $environment);
                $process->mustRun();
            }
            self::assertStringContainsString('Local festival fixtures: ok; items=9.', $process->getOutput());
            self::assertDirectoryDoesNotExist($project . '/config/local');
            self::assertDirectoryExists($project . '/var/cache/dev');
            $database = new PDO('sqlite:' . $directory . '/index.sqlite');
            $statement = $database->query('SELECT COUNT(*) FROM tidkula_publication');
            self::assertInstanceOf(PDOStatement::class, $statement);
            self::assertSame(9, $statement->fetchColumn());
            $process->mustRun();
            self::assertStringNotContainsString('conflict', $process->getOutput() . $process->getErrorOutput());
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public function testAnInvalidDeploymentSecretHasAPrivateHttpStartupFailure(): void
    {
        $script = <<<'PHP'
            ob_start();
            require $argv[1];
            echo json_encode(['status' => http_response_code(), 'body' => ob_get_clean()], JSON_THROW_ON_ERROR);
            PHP;
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-r', $script, __DIR__ . '/../public/index.php'], env: [
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => 'tidkula-local-development-only',
        ]);
        $process->mustRun();
        self::assertSame(['status' => 503, 'body' => 'temporarily unavailable'], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('Set a private APP_SECRET', $process->getErrorOutput());
        self::assertMatchesRegularExpression('~Secret\.php:[0-9]+~', $process->getErrorOutput());
    }

    public function testThePublicSecretCannotBootProduction(): void
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/console', 'about'], env: [
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => 'tidkula-local-development-only',
        ]);
        $process->run();
        self::assertFalse($process->isSuccessful());
        self::assertStringContainsString('Set a private APP_SECRET', $process->getErrorOutput());
    }

    public function testProcessSettingsSurviveWhenTheSapiOmitsThemFromSuperglobals(): void
    {
        $settings = [
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => 'isolated-bootstrap-test-secret-at-least-32-characters',
            'TIDKULA_DATABASE_PATH' => '/tmp/tidkula-bootstrap-test.sqlite',
            'TIDKULA_TABLE_PREFIX' => 'custom_', 'TIDKULA_BUSY_TIMEOUT_MS' => '25',
            'TIDKULA_FUTURE_SETTING' => 'future-process-value', 'APP_FUTURE_SETTING' => 'future-app-value',
        ];
        $script = <<<'PHP'
            $names = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
            foreach ($names as $name) {
                unset($_SERVER[$name], $_ENV[$name]);
            }
            require $argv[1];
            echo json_encode(array_intersect_key($_SERVER, array_flip($names)), JSON_THROW_ON_ERROR);
            PHP;
        // A fresh SAPI has no parent test bootstrap's Dotenv provenance marker.
        $process = new Process([PHP_BINARY, '-r', $script, __DIR__ . '/../config/bootstrap.php', json_encode(array_keys($settings), JSON_THROW_ON_ERROR)], env: $settings + ['SYMFONY_DOTENV_VARS' => false]);
        $process->setTimeout(5);
        $process->mustRun();
        $actual = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($actual);
        ksort($settings);
        ksort($actual);
        self::assertSame($settings, $actual);
    }
}

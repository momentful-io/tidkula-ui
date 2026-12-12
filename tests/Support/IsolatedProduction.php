<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests\Support;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class IsolatedProduction
{
    private string $directory;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/tidkula-production-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir($this->directory . '/config', 0700);
        $source = dirname(__DIR__, 2);
        foreach (['src', 'templates', 'translations', 'config/packages'] as $name) {
            $files->mirror($source . '/' . $name, $this->directory . '/' . $name);
        }
        foreach (['composer.json', '.env', 'config/bootstrap.php', 'config/bundles.php', 'config/services.yaml', 'config/services_dev.yaml', 'config/routes.yaml', 'public/index.php'] as $name) {
            $files->copy($source . '/' . $name, $this->directory . '/' . $name);
        }
        $files->symlink(realpath($source . '/vendor') ?: $source . '/vendor', $this->directory . '/vendor');
    }

    /** @param array<string,string|false> $environment */
    public function process(string $script, array $environment = []): Process
    {
        $bootstrap = <<<'PHP'
            $project = $argv[1];
            $loader = require $project . '/vendor/autoload.php';
            $classes = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project . '/src')) as $file) {
                if ($file->isFile() && 'php' === $file->getExtension()) {
                    $name = substr($file->getPathname(), strlen($project . '/src/'), -4);
                    $classes['App\\' . str_replace('/', '\\', $name)] = $file->getPathname();
                }
            }
            $loader->addClassMap($classes);
            require $project . '/config/bootstrap.php';
            if ((new App\Kernel('prod', false))->getProjectDir() !== $project) {
                throw new RuntimeException('The production child is not isolated.');
            }
            PHP;
        return new Process([PHP_BINARY, '-r', $bootstrap . "\n" . $script, $this->directory], env: array_replace([
            'APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_SECRET' => str_repeat('s', 64),
            // Older Symfony Process versions pass on PHPUnit's Dotenv list, letting .env overwrite APP_SECRET.
            'SYMFONY_DOTENV_VARS' => false,
            'TIDKULA_DATABASE_PATH' => $this->directory . '/index.sqlite',
            'SYMFONY_TRUSTED_HOSTS' => false, 'SYMFONY_TRUSTED_PROXIES' => false,
        ], $environment));
    }

    public function remove(): void
    {
        (new Filesystem())->remove($this->directory);
    }
}

<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Configuration\Settings;
use App\EventSubscriber\SecurityHeaders;
use App\Tests\Support\UiTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SecurityHeadersTest extends UiTestCase
{
    private const POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; font-src 'self'; "
        . "img-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function testPagesErrorsRedirectsAndDateResponsesHaveTheDefaultPolicy(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        foreach (['http', 'https'] as $scheme) {
            foreach ([['/', 200], ['/missing', 404], ['/sources', 301], ['/date/missing', 404], ['/date/service', 503]] as [$path, $status]) {
                $client->request('GET', $scheme . '://localhost' . $path);
                self::assertResponseStatusCodeSame($status);
                self::assertResponseHeaderSame('Content-Security-Policy', self::POLICY);
                self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
                self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
                self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
                if ('https' === $scheme) {
                    self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000');
                } else {
                    self::assertResponseNotHasHeader('Strict-Transport-Security');
                }
                if ('/date/service' === $path) {
                    self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
                } else {
                    self::assertResponseNotHasHeader('Access-Control-Allow-Origin');
                }
            }
        }
        $client->request('GET', '/');
        self::assertCount(1, self::nodes('//head/script[@src="/assets/theme.js" and not(@defer) and not(@async)]'));
        self::assertCount(0, self::nodes('//script[not(@src) and (not(@type) or @type!="application/json")] | //*[@style]'));
    }

    public function testThePlainErrorFallbackKeepsThePolicy(): void
    {
        $client = self::createClient();
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $twig->setLoader(new ArrayLoader(['search/index.html.twig' => '{{ missing_function() }}']));
        $client->request('GET', 'https://localhost/');
        self::assertResponseStatusCodeSame(503);
        self::assertSame('temporarily unavailable', $client->getResponse()->getContent());
        self::assertResponseHeaderSame('Content-Security-Policy', self::POLICY);
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
    }

    /** @return iterable<string,array{bool,int,?string}> */
    public static function hstsPolicies(): iterable
    {
        yield 'HTTP omits HSTS' => [false, 600, null];
        yield 'HTTPS uses configured duration' => [true, 600, 'max-age=600'];
        yield 'edge-owned HSTS' => [true, 0, null];
    }

    #[DataProvider('hstsPolicies')]
    public function testAConfiguredPolicyAndHstsOwnershipAreApplied(bool $secure, int $seconds, ?string $expected): void
    {
        $policy = "default-src 'none'; script-src 'self'";
        $response = new Response(headers: ['Strict-Transport-Security' => 'max-age=1']);
        $event = new ResponseEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create(($secure ? 'https' : 'http') . '://index.example/'),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );
        (new SecurityHeaders(new Settings(contentSecurityPolicy: $policy, hstsMaxAgeSeconds: $seconds)))->response($event);
        self::assertSame($policy, $response->headers->get('Content-Security-Policy'));
        self::assertSame($expected, $response->headers->get('Strict-Transport-Security'));
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidPolicies(): iterable
    {
        yield 'empty' => [['contentSecurityPolicy' => '']];
        yield 'blank' => [['contentSecurityPolicy' => '  ']];
        yield 'header injection' => [['contentSecurityPolicy' => "default-src 'self'\r\nX-Test: value"]];
        yield 'control character' => [['contentSecurityPolicy' => "default-src\t'self'"]];
        yield 'invalid directive name' => [['contentSecurityPolicy' => "script_src 'self'"]];
        yield 'duplicate directives' => [['contentSecurityPolicy' => "default-src 'self'; DEFAULT-SRC 'none'"]];
        yield 'no directives' => [['contentSecurityPolicy' => '; ;']];
        yield 'oversized header' => [['contentSecurityPolicy' => str_repeat('a', 8193)]];
        yield 'negative HSTS' => [['hstsMaxAgeSeconds' => -1]];
    }

    /** @param array<string,mixed> $values */
    #[DataProvider('invalidPolicies')]
    public function testInvalidPoliciesAreRejected(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Settings(...$values);
    }

    public function testExternalYamlAndEnvironmentSettingsReachThePolicy(): void
    {
        $project = $this->directory . '/app';
        $files = new Filesystem();
        $files->mkdir($project . '/config');
        foreach (['src', 'dev', 'bin', 'templates', 'translations', 'config/packages'] as $name) {
            $files->mirror(__DIR__ . '/../' . $name, $project . '/' . $name);
        }
        foreach (['composer.json', '.env', 'config/bootstrap.php', 'config/bundles.php', 'config/services.yaml', 'config/services_dev.yaml', 'config/routes.yaml'] as $name) {
            $files->copy(__DIR__ . '/../' . $name, $project . '/' . $name);
        }
        $files->symlink(realpath(__DIR__ . '/../vendor') ?: __DIR__ . '/../vendor', $project . '/vendor');
        file_put_contents($project . '/config/packages/header-test.yaml', <<<'YAML'
            tidkula_ui:
                content_security_policy: '%env(HEADER_TEST_CSP)%'
                hsts_max_age_seconds: '%env(int:HEADER_TEST_HSTS)%'
            YAML);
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
            require $project . '/config/bootstrap.php';
            $kernel = new App\Kernel('dev', false);
            if ($kernel->getProjectDir() !== $project) {
                throw new RuntimeException('The header settings child is not isolated.');
            }
            $kernel->boot();
            $settings = $kernel->getContainer()->get(App\Configuration\Settings::class);
            echo json_encode($settings->securityPolicy->headers(true), JSON_THROW_ON_ERROR);
            $kernel->shutdown();
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script, $project], env: [
            'APP_ENV' => 'dev', 'APP_DEBUG' => '0', 'APP_SECRET' => 'header-settings-child-private-fixture-secret',
            'TIDKULA_DATABASE_PATH' => $this->directory . '/external.sqlite',
            'HEADER_TEST_CSP' => "default-src 'none'; script-src 'self'", 'HEADER_TEST_HSTS' => '600',
        ]);
        $process->mustRun();
        self::assertSame([
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'",
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
            'Strict-Transport-Security' => 'max-age=600',
        ], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist($this->directory . '/external.sqlite');
    }
}

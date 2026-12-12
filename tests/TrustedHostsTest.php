<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Tests;

use App\Tests\Support\IsolatedProduction;
use PHPUnit\Framework\TestCase;

final class TrustedHostsTest extends TestCase
{
    public function testTheProcessTrustedHostsSettingRejectsAnotherHost(): void
    {
        $script = <<<'PHP'
            unset($_SERVER['SYMFONY_TRUSTED_HOSTS'], $_ENV['SYMFONY_TRUSTED_HOSTS']);
            $kernel = new App\Kernel('prod', false);
            $previousHosts = Symfony\Component\HttpFoundation\Request::getTrustedHosts();
            $previousProxies = Symfony\Component\HttpFoundation\Request::getTrustedProxies();
            $previousHeaders = Symfony\Component\HttpFoundation\Request::getTrustedHeaderSet();
            $statuses = [];
            try {
                foreach (['index.example', 'other.example'] as $host) {
                    $request = Symfony\Component\HttpFoundation\Request::create('https://' . $host . '/');
                    $response = $kernel->handle($request);
                    $statuses[] = $response->getStatusCode();
                    $kernel->terminate($request, $response);
                }
            } finally {
                $kernel->shutdown();
                Symfony\Component\HttpFoundation\Request::setTrustedHosts($previousHosts);
                Symfony\Component\HttpFoundation\Request::setTrustedProxies($previousProxies, $previousHeaders);
            }
            echo json_encode($statuses, JSON_THROW_ON_ERROR);
            PHP;
        $project = new IsolatedProduction();
        try {
            $process = $project->process($script, ['SYMFONY_TRUSTED_HOSTS' => '^index\.example$']);
            $process->mustRun();
            self::assertSame([200, 400], json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $project->remove();
        }
    }
}

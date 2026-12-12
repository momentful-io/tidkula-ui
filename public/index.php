<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

use App\Http\SecurityPolicy;
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

$request = null;
try {
    require dirname(__DIR__) . '/config/bootstrap.php';
    $request = Request::createFromGlobals();
    $kernel = new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
    $response = $kernel->handle($request);
} catch (Throwable $error) {
    // Container/boot failures happen before the normal exception subscriber exists.
    error_log(sprintf(
        'Tidkula UI startup failed (%s): %s in %s:%d',
        $error::class,
        $error->getMessage(),
        $error->getFile(),
        $error->getLine(),
    ));
    require_once dirname(__DIR__) . '/src/Http/SecurityPolicy.php';
    $secure = $request instanceof Request ? $request->isSecure()
        : isset($_SERVER['HTTPS']) && !in_array(strtolower((string) $_SERVER['HTTPS']), ['', 'off', '0'], true);
    $startupHeaders = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']
        + (new SecurityPolicy())->headers($secure);
    http_response_code(503);
    foreach ($startupHeaders as $name => $value) {
        header($name . ': ' . $value);
    }
    echo 'temporarily unavailable';
    return;
}
$response->send();
$kernel->terminate($request, $response);

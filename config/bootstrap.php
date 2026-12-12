<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

// Some web SAPIs omit process variables from both superglobals (variables_order=GPCS).
// Preserve application settings before Dotenv applies development defaults.
foreach (getenv() as $name => $value) {
    if ((str_starts_with($name, 'APP_') || str_starts_with($name, 'TIDKULA_'))
        && !isset($_SERVER[$name]) && !isset($_ENV[$name])) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
}

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

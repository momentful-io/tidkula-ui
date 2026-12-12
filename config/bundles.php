<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Tidkula\Core\TidkulaCoreBundle;

return [
    FrameworkBundle::class => ['all' => true],
    TwigBundle::class => ['all' => true],
    TidkulaCoreBundle::class => ['all' => true],
];

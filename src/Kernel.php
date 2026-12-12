<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App;

use App\Configuration\Secret;
use App\Configuration\SourceCode;
use App\Configuration\TidkulaUiExtension;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->registerExtension(new TidkulaUiExtension());
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                // Routing traces include request addresses, even for rejected searches.
                if ($container->hasDefinition('router_listener')) {
                    $container->getDefinition('router_listener')->setArgument('$logger', null);
                }
            }
        });
    }

    public function boot(): void
    {
        parent::boot();
        // Validate deployment settings even for CLI startup, before serving a page.
        $this->getContainer()->get(SourceCode::class);
        $this->getContainer()->get(Secret::class);
    }
}

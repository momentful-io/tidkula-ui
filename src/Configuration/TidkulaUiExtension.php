<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Configuration;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\AbstractExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class TidkulaUiExtension extends AbstractExtension
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $children = $definition->rootNode()->children();
        foreach (['search_per_page', 'search_max_pages', 'list_per_page', 'list_max_pages',
            'description_length', 'past_after_days', 'publisher_entries', 'hsts_max_age_seconds'] as $name) {
            $children->integerNode($name)->end();
        }
        $children->booleanNode('hide_past')->end();
        $children->scalarNode('timezone')->end();
        $children->scalarNode('imprint_file')->end();
        $children->scalarNode('content_security_policy')->end();
        $children->arrayNode('categories')->variablePrototype()->end()->performNoDeepMerging()->end();
    }

    /** @param array<string,mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $settings = $container->register(Settings::class, Settings::class)->setPublic(true);
        foreach ($config as $name => $value) {
            $settings->setArgument('$' . lcfirst(Container::camelize($name)), $value);
        }
    }
}

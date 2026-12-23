<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

/*
 * The storefront's part (controllers, page subscribers), loaded by PayDotComPayments::build() only where
 * Shopware's storefront is installed.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()
        ->autowire()
        ->autoconfigure();

    $services->load('PayCom\\Shopware\\Storefront\\', '../../Storefront/');
    $services->load('PayCom\\Shopware\\Storefront\\Controller\\', '../../Storefront/Controller/')->public();
};

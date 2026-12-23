<?php

declare(strict_types=1);

namespace PayCom\Shopware;

use Doctrine\DBAL\Connection;
use PayCom\Shopware\Checkout\CustomerReference;
use PayCom\Shopware\Connect\ConnectService;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Storefront\Storefront;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Pay.com payments for Shopware 6.6 and 6.7. The services, routes, payment method and tables; the
 * storefront's part only where Shopware's storefront is installed (a headless shop pays through the
 * Store API routes).
 */
class PayDotComPayments extends Plugin
{
    public const VERSION = '1.0.0';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        if (self::hasStorefront()) {
            (new PhpFileLoader($container, new FileLocator($this->getPath() . '/Resources/config')))->load('storefront.php');
        }
    }

    public function configureRoutes(RoutingConfigurator $routes, string $environment): void
    {
        $routes->import($this->getPath() . '/Controller', 'attribute');
        if (self::hasStorefront()) {
            $routes->import($this->getPath() . '/Storefront/Controller', 'attribute');
        }
    }

    // The payment method is written in the system language, whatever language the admin who installs
    // the plugin works in: Shopware refuses a new entity without that language's texts.

    public function install(InstallContext $installContext): void
    {
        $this->payments()->install(Context::createCLIContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->payments()->install(Context::createCLIContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->payments()->setActive(true, Context::createCLIContext());
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        $this->payments()->setActive(false, Context::createCLIContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        // Shopware keeps a payment method that orders use: deactivated, never deleted.
        $this->payments()->setActive(false, Context::createCLIContext());
        if ($uninstallContext->keepUserData()) {
            return;
        }
        $this->disconnect();
        $connection = $this->container?->get(Connection::class);
        if ($connection instanceof Connection) {
            foreach (['pay_com_order_link', 'pay_com_webhook_event', 'pay_com_saved_card', 'pay_com_cart_session', 'pay_com_lock'] as $table) {
                $connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
            }
            $connection->executeStatement("DELETE FROM `system_config` WHERE `configuration_key` LIKE 'PayDotComPayments.%'");
            $path = '$.' . CustomerReference::FIELD;
            $connection->executeStatement(
                'UPDATE `customer` SET `custom_fields` = JSON_REMOVE(`custom_fields`, :path) WHERE JSON_EXTRACT(`custom_fields`, :path) IS NOT NULL',
                ['path' => $path]
            );
        }
    }

    public function executeComposerCommands(): bool
    {
        return false;
    }

    public static function hasStorefront(): bool
    {
        return class_exists(Storefront::class);
    }

    /** At Pay.com too: the webhook endpoints and keys Connect made for this shop, as far as it answers. */
    private function disconnect(): void
    {
        try {
            if ($this->container !== null) {
                ConnectService::fromContainer($this->container)->disconnectAll();
            }
        } catch (\Throwable) {
            // Uninstalling never waits for Pay.com: a key left there is revoked in its dashboard.
        }
    }

    private function payments(): PaymentMethodInstaller
    {
        if ($this->container === null) {
            throw new \LogicException('The plugin has no container yet.');
        }

        return PaymentMethodInstaller::fromContainer($this->container);
    }
}

<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\DBAL\Connection;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger as Monolog;
use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Vendor\Commerce\Support\Lock;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Api\Transport;
use PayCom\Shopware\Entity\OrderExtension;
use PayCom\Shopware\Entity\OrderLink\OrderLinkDefinition;
use PayCom\Shopware\Entity\SavedCard\SavedCardDefinition;
use PayCom\Shopware\Entity\WebhookEvent\WebhookEventDefinition;
use PayCom\Shopware\Payment\PayComPaymentHandler;
use PayCom\Shopware\Support\DbLock;
use PayCom\Shopware\Support\Logger;
use PayCom\Shopware\Support\RateLimit;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\DoctrineDbalStore;

/*
 * The plugin's services, for Shopware 6.6 and 6.7 (PHP configuration: 6.7 deprecates XML). The
 * storefront's part is in storefront.php, loaded only where the storefront is installed.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()
        ->autowire()
        ->autoconfigure()
        ->bind('$linkRepository', service('pay_com_order_link.repository'))
        ->bind('$eventRepository', service('pay_com_webhook_event.repository'))
        ->bind('$cardRepository', service('pay_com_saved_card.repository'))
        ->bind('$orderRepository', service('order.repository'))
        ->bind('$transactionRepository', service('order_transaction.repository'))
        ->bind('$customerRepository', service('customer.repository'))
        ->bind('$salesChannelRepository', service('sales_channel.repository'))
        ->bind('$refundRepository', service('order_transaction_capture_refund.repository'))
        ->bind('$deliveryRepository', service('order_delivery.repository'))
        ->bind('$domainRepository', service('sales_channel_domain.repository'))
        ->bind('$paymentMethodRepository', service('payment_method.repository'))
        ->bind('$salesChannelCountryRepository', service('sales_channel.country.repository'))
        ->bind('$customerAddressRepository', service('customer_address.repository'))
        ->bind('$salutationRepository', service('salutation.repository'))
        ->bind(\Shopware\Core\Checkout\Customer\SalesChannel\AbstractRegisterRoute::class . ' $registerRoute', service(\Shopware\Core\Checkout\Customer\SalesChannel\RegisterRoute::class))
        ->bind(\Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute::class . ' $cartOrderRoute', service(\Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute::class))
        ->bind(\Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute::class . ' $shippingMethodRoute', service(\Shopware\Core\Checkout\Shipping\SalesChannel\ShippingMethodRoute::class))
        ->bind(\Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory::class . ' $contextFactory', service(\Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory::class))
        ->bind(\Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface::class . ' $contextService', service(\Shopware\Core\System\SalesChannel\Context\SalesChannelContextService::class))
        ->bind(\Psr\Cache\CacheItemPoolInterface::class . ' $cache', service('cache.object'));

    $services->load('PayCom\\Shopware\\', '../../')
        ->exclude([
            '../../Resources',
            // commerce-core, in the release build (PHP-Scoper puts it at src/Vendor/Commerce).
            '../../Vendor',
            '../../Migration',
            '../../Storefront',
            '../../Entity',
            '../../PayDotComPayments.php',
            '../../Payment/PayComPaymentHandler.php',
            '../../Payment/UseWalletButton.php',
            '../../Order/OrderGateway.php',
            '../../Order/PaymentRecorded.php',
            '../../Order/PaymentState.php',
            '../../Api/MissingKey.php',
            '../../Checkout/AttachRefused.php',
            '../../Checkout/SubscriptionCart.php',
            '../../Support/TooManySessions.php',
            '../../Webhook/ProcessWebhookEvent.php',
            '../../ScheduledTask/*Task.php',
            '../../Order/PaymentActionFailed.php',
            '../../Connect/Notice.php',
            '../../Express/ExpressRefused.php',
            '../../Express/ExpressRestart.php',
        ]);

    $services->set(\PayCom\Shopware\ScheduledTask\ReconcileTask::class)->tag('shopware.scheduled.task');
    $services->set(\PayCom\Shopware\ScheduledTask\ReconcileTaskHandler::class)
        ->arg('$scheduledTaskRepository', service('scheduled_task.repository'))
        ->arg('$exceptionLogger', service('logger'));
    $services->set(\PayCom\Shopware\ScheduledTask\CaptureCheckTask::class)->tag('shopware.scheduled.task');
    $services->set(\PayCom\Shopware\ScheduledTask\CaptureCheckTaskHandler::class)
        ->arg('$scheduledTaskRepository', service('scheduled_task.repository'))
        ->arg('$exceptionLogger', service('logger'));
    $services->set(\PayCom\Shopware\ScheduledTask\RefreshMethodsTask::class)->tag('shopware.scheduled.task');
    $services->set(\PayCom\Shopware\ScheduledTask\RefreshMethodsTaskHandler::class)
        ->arg('$scheduledTaskRepository', service('scheduled_task.repository'))
        ->arg('$exceptionLogger', service('logger'));

    $services->load('PayCom\\Shopware\\Controller\\', '../../Controller/')->public();

    // DAL: the order link, webhook events and saved cards; order.payComLink for the admin.
    $services->set(OrderLinkDefinition::class)->tag('shopware.entity.definition');
    $services->set(WebhookEventDefinition::class)->tag('shopware.entity.definition');
    $services->set(SavedCardDefinition::class)->tag('shopware.entity.definition');
    $services->set(OrderExtension::class)->tag('shopware.entity.extension');

    // Registered under its own id only (see PayComPaymentHandler::IDENTIFIER), so it is excluded above.
    $services->set(PayComPaymentHandler::IDENTIFIER, PayComPaymentHandler::class)->tag('shopware.payment.method');

    $services->alias(HttpTransport::class, Transport::class);
    $services->set(ClientFactory::class)->arg('$shopwareVersion', '%kernel.shopware_version%');

    // The per-order finalize lock: Symfony Lock on the database (pay_com_lock).
    $services->set('pay_com.lock_store', DoctrineDbalStore::class)
        ->args([service(Connection::class), ['db_table' => 'pay_com_lock']]);
    $services->set('pay_com.lock_factory', LockFactory::class)->args([service('pay_com.lock_store')]);
    $services->set(DbLock::class)->arg('$factory', service('pay_com.lock_factory'));
    $services->alias(Lock::class, DbLock::class);

    // var/log/pay_com_<env>-<date>.log, through commerce-core's RedactingLogger (Support\Logger).
    $services->set('pay_com.log_handler', RotatingFileHandler::class)
        ->args(['%kernel.logs_dir%/pay_com_%kernel.environment%.log', 14, 'info']);
    $services->set('pay_com.monolog', Monolog::class)
        ->args(['pay_com', [service('pay_com.log_handler')]]);
    $services->set(Logger::class)->arg('$logger', service('pay_com.monolog'));

    $services->set(RateLimit::class)
        ->arg('$cache', service('cache.rate_limiter'))
        ->arg('$secret', '%kernel.secret%');
};

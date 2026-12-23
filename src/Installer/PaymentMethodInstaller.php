<?php

declare(strict_types=1);

namespace PayCom\Shopware\Installer;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\PayDotComPayments;
use PayCom\Shopware\Payment\PayComPaymentHandler;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\Util\PluginIdProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pay.com's Shopware payment methods, all on the one handler (PayComPaymentHandler::IDENTIFIER):
 *
 * - the main one, `pay_dot_com_payments`: the card (with saved cards and subscriptions), and with
 *   the drop-in or the "one option" layout every method inside it;
 * - with "Each payment method is its own option", one per method of the merchant's Pay.com account
 *   (`pay_dot_com_payments_<type>`: Apple Pay, Google Pay, PayPal, …), and "Other payment methods"
 *   (`pay_dot_com_payments_other`) for what a session offers beyond them.
 *
 * sync() keeps them in step with the account's lists (AccountMethodLists): a new method gets its
 * payment method, assigned to the sales channels the main one is in; a method no list offers any
 * more is deactivated, never deleted (its orders keep it, and refund through it), and comes back
 * when a list offers it again. A method the merchant switched off stays off. `afterOrderEnabled`
 * lets a shopper pay again from Shopware's "complete payment" page.
 *
 * Activating and deactivating the plugin keep the merchant's choice too: deactivating switches off
 * the methods that are on and marks them (`customFields.pay_com_plugin_off`), and activating switches
 * on only those, and the main method the first time (install creates it off and marked). A method the
 * merchant switched off stays off, and one the merchant switched on while the plugin was off stays on.
 */
class PaymentMethodInstaller
{
    public const TECHNICAL_NAME = 'pay_dot_com_payments';

    /** A method's own payment method: the prefix and the SDK's type. */
    public const TYPE_PREFIX = self::TECHNICAL_NAME . '_';

    /** In a method's custom fields: the plugin deactivated it because no list offers it any more. */
    public const DROPPED = 'pay_com_dropped';

    /**
     * In a method's custom fields: switched off by deactivating or uninstalling the plugin, or created
     * off at install; activating the plugin switches it on.
     */
    public const PLUGIN_OFF = 'pay_com_plugin_off';

    /**
     * @param EntityRepository<PaymentMethodCollection> $paymentMethodRepository
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $paymentMethodRepository,
        private readonly EntityRepository $salesChannelRepository,
        private readonly PluginIdProvider $pluginIdProvider,
    ) {
    }

    public static function fromContainer(ContainerInterface $container): self
    {
        $repository = $container->get('payment_method.repository');
        $salesChannels = $container->get('sales_channel.repository');
        $plugins = $container->get(PluginIdProvider::class);
        if (!$repository instanceof EntityRepository || !$salesChannels instanceof EntityRepository || !$plugins instanceof PluginIdProvider) {
            throw new \LogicException('Shopware\'s payment method repository is missing.');
        }

        /** @var EntityRepository<PaymentMethodCollection> $repository */
        /** @var EntityRepository<SalesChannelCollection> $salesChannels */
        return new self($repository, $salesChannels, $plugins);
    }

    /**
     * The method type a Pay.com payment method pays: "card" for the main one, the SDK's type for a
     * method's own, "other"; null for anything else.
     */
    public static function typeOf(?string $technicalName): ?string
    {
        if ($technicalName === self::TECHNICAL_NAME) {
            return PaymentMethods::CARD;
        }
        if ($technicalName === null || !str_starts_with($technicalName, self::TYPE_PREFIX)) {
            return null;
        }
        $type = substr($technicalName, \strlen(self::TYPE_PREFIX));

        return PaymentMethods::isType($type) && $type !== PaymentMethods::CARD ? $type : null;
    }

    public static function technicalName(string $type): string
    {
        return $type === PaymentMethods::CARD ? self::TECHNICAL_NAME : self::TYPE_PREFIX . $type;
    }

    /** The type of a Pay.com payment method, or null for another handler's. */
    public static function typeOfMethod(?PaymentMethodEntity $method): ?string
    {
        if ($method === null || $method->getHandlerIdentifier() !== PayComPaymentHandler::IDENTIFIER) {
            return null;
        }

        // The handler is Pay.com's: a method without a technical name of ours pays like the main one.
        return self::typeOf($method->getTechnicalName()) ?? PaymentMethods::CARD;
    }

    public function install(Context $context): void
    {
        $pluginId = $this->pluginIdProvider->getPluginIdByBaseClass(PayDotComPayments::class, $context);
        $existing = $this->mainId($context);
        $data = [
            'id' => $existing ?? Uuid::randomHex(),
            'handlerIdentifier' => PayComPaymentHandler::IDENTIFIER,
            'technicalName' => self::TECHNICAL_NAME,
            'pluginId' => $pluginId,
            'afterOrderEnabled' => true,
        ];
        if ($existing === null) {
            $data += [
                'name' => 'Pay.com',
                'description' => 'Cards, wallets and local payment methods',
                // Off until the plugin is activated, which switches it on the first time.
                'active' => false,
                'customFields' => [self::PLUGIN_OFF => true],
            ];
        }
        $this->paymentMethodRepository->upsert([$data], $context);
    }

    /**
     * Deactivating (or uninstalling) the plugin switches off the methods that are on and marks them;
     * activating it switches on only the ones marked so (the main one, the first time, from install),
     * never one the merchant switched off, and never one the plugin deactivated because no list
     * offers it (sync() brings that back). The ones it doesn't touch keep what the merchant chose.
     */
    public function setActive(bool $active, Context $context): void
    {
        $updates = [];
        foreach ($this->all($context) as $method) {
            if (!$active) {
                if ($method->getActive()) {
                    $updates[] = ['id' => $method->getId(), 'active' => false, 'customFields' => [self::PLUGIN_OFF => true]];
                }

                continue;
            }
            if (!self::pluginOff($method)) {
                continue;
            }
            $updates[] = self::dropped($method)
                ? ['id' => $method->getId(), 'customFields' => [self::PLUGIN_OFF => false]]
                : ['id' => $method->getId(), 'active' => true, 'customFields' => [self::PLUGIN_OFF => false]];
        }
        if ($updates !== []) {
            $this->paymentMethodRepository->update($updates, $context);
        }
    }

    /** The main payment method's id (the card's). */
    public function mainId(Context $context): ?string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('technicalName', self::TECHNICAL_NAME));

        return $this->paymentMethodRepository->searchIds($criteria, $context)->firstId();
    }

    /**
     * Every Pay.com payment method by its type.
     *
     * @return array<string, PaymentMethodEntity> type => method
     */
    public function byType(Context $context): array
    {
        $methods = [];
        foreach ($this->all($context) as $method) {
            $type = self::typeOf($method->getTechnicalName());
            if ($type !== null) {
                $methods[$type] = $method;
            }
        }

        return $methods;
    }

    /**
     * One payment method per type, and "Other payment methods"; deactivate those `offered` no longer
     * names, reactivate those it names again.
     *
     * @param string[] $types the methods that get a payment method of their own (never the card's)
     * @param string[] $offered the methods some list offers now (the wallets always)
     * @return array{created: list<string>, dropped: list<string>, back: list<string>}
     */
    public function sync(array $types, array $offered, Context $context): array
    {
        $types = PaymentMethods::optionTypes($types);
        $types[] = PaymentMethods::OTHER;
        $existing = $this->byType($context);
        $main = $existing[PaymentMethods::CARD] ?? null;
        if ($main === null) {
            $this->install($context);
            $existing = $this->byType($context);
            $main = $existing[PaymentMethods::CARD] ?? null;
        }
        if ($main === null) {
            throw new \LogicException('Pay.com\'s payment method is missing.');
        }

        $pluginId = $this->pluginIdProvider->getPluginIdByBaseClass(PayDotComPayments::class, $context);
        $writes = [];
        $created = [];
        $dropped = [];
        $back = [];
        foreach ($types as $index => $type) {
            $method = $existing[$type] ?? null;
            $isOffered = $type === PaymentMethods::OTHER || \in_array($type, $offered, true);
            if ($method === null) {
                $id = Uuid::randomHex();
                $created[$type] = $id;
                $writes[] = [
                    'id' => $id,
                    'handlerIdentifier' => PayComPaymentHandler::IDENTIFIER,
                    'technicalName' => self::technicalName($type),
                    'pluginId' => $pluginId,
                    'afterOrderEnabled' => true,
                    'name' => PaymentMethods::name($type),
                    'active' => $main->getActive() && $isOffered,
                    'position' => $main->getPosition() + 1 + $index,
                    'customFields' => [self::DROPPED => !$isOffered],
                ];

                continue;
            }
            if (!$isOffered && $method->getActive()) {
                $dropped[] = $type;
                $writes[] = ['id' => $method->getId(), 'active' => false, 'customFields' => [self::DROPPED => true]];
            } elseif ($isOffered && self::dropped($method)) {
                $back[] = $type;
                $writes[] = ['id' => $method->getId(), 'active' => $main->getActive(), 'customFields' => [self::DROPPED => false]];
            }
        }
        if ($writes !== []) {
            $this->paymentMethodRepository->upsert($writes, $context);
        }
        if ($created !== []) {
            $this->assignLikeMain($main->getId(), array_values($created), $context);
        }

        return ['created' => array_keys($created), 'dropped' => $dropped, 'back' => $back];
    }

    /**
     * The ids of a search, as strings: Shopware 6.6 types them as strings or composite keys (arrays).
     *
     * @param array<mixed> $ids
     *
     * @return list<string>
     */
    private static function stringIds(array $ids): array
    {
        $strings = [];
        foreach ($ids as $id) {
            if (\is_string($id)) {
                $strings[] = $id;
            }
        }

        return $strings;
    }

    /**
     * New methods go where the main one is; after that, which sales channel offers which is the
     * merchant's (Shopware's sales channel settings).
     *
     * @param list<string> $methodIds
     */
    private function assignLikeMain(string $mainId, array $methodIds, Context $context): void
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('paymentMethods.id', $mainId));
        $salesChannelIds = self::stringIds($this->salesChannelRepository->searchIds($criteria, $context)->getIds());
        $updates = [];
        foreach ($salesChannelIds as $salesChannelId) {
            $updates[] = [
                'id' => $salesChannelId,
                'paymentMethods' => array_map(static fn (string $id): array => ['id' => $id], $methodIds),
            ];
        }
        if ($updates !== []) {
            $this->salesChannelRepository->update($updates, $context);
        }
    }

    private static function dropped(PaymentMethodEntity $method): bool
    {
        return ($method->getCustomFields()[self::DROPPED] ?? false) === true;
    }

    private static function pluginOff(PaymentMethodEntity $method): bool
    {
        return ($method->getCustomFields()[self::PLUGIN_OFF] ?? false) === true;
    }

    /**
     * @return list<PaymentMethodEntity>
     */
    private function all(Context $context): array
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('handlerIdentifier', PayComPaymentHandler::IDENTIFIER));

        return array_values($this->paymentMethodRepository->search($criteria, $context)->getEntities()->getElements());
    }
}

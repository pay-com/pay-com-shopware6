<?php

declare(strict_types=1);

namespace PayCom\Shopware\Express;

use PayCom\Shopware\Vendor\Commerce\Support\Money;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartCalculator;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Shipping\Cart\Error\ShippingMethodBlockedError;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Content\Product\State;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Prices a cart for the wallet sheet with Shopware's own cart calculation (prices, promotions, rules,
 * taxes, shipping costs) at the address the sheet gives, in memory: nothing the shopper keeps changes.
 * The shipping options are the sales channel's shipping methods available there, each priced.
 *
 * The context is the shopper's (signed-in customers keep their prices and rules), with the sheet's
 * country and state as the place it ships to, Pay.com as the payment method, and the method picked.
 */
class ExpressPricer
{
    private const MAX_OPTIONS = 8;

    public function __construct(
        private readonly CartCalculator $calculator,
        private readonly AbstractSalesChannelContextFactory $contextFactory,
        private readonly AbstractShippingMethodRoute $shippingMethodRoute,
        private readonly ExpressAvailability $availability,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array{country: CountryEntity, stateId: ?string}|null $location null: where the shopper's context ships to
     * @return array{quote: array{total: array{amount: string, label: string}, lineItems: list<array{label: string, amount: string, kind: string}>, shippingOptions: list<array{id: string, label: string, amount: string}>}, ships: bool, cart: Cart, shippingMethodId: ?string}
     *
     * @throws ExpressRefused
     */
    public function price(Cart $cart, SalesChannelContext $shopper, ?array $location, string $shippingMethodId): array
    {
        $context = $this->context($shopper, $location, null);
        $calculated = $this->calculator->calculate(clone $cart, $context);
        self::assertBuyable($calculated);
        if (!$this->availability->allowedFor($context)) {
            throw new ExpressRefused('payCom.express.unavailable', 'Pay.com is not available for this cart.');
        }
        $ships = $calculated->getLineItems()->hasLineItemWithState(State::IS_PHYSICAL);
        if (!$ships) {
            return ['quote' => $this->summary($calculated, $context, []), 'ships' => false, 'cart' => $calculated, 'shippingMethodId' => null];
        }

        $options = [];
        $priced = [];
        $methods = $this->shippingMethodRoute->load(new Request(['onlyAvailable' => true]), $context, new Criteria())->getShippingMethods();
        foreach ($methods as $method) {
            if (\count($options) >= self::MAX_OPTIONS) {
                break;
            }
            $withMethod = $this->context($shopper, $location, $method->getId());
            $methodCart = $this->calculator->calculate(clone $cart, $withMethod);
            if ($methodCart->getErrors()->filterInstance(ShippingMethodBlockedError::class)->count() > 0 || $methodCart->getDeliveries()->count() === 0) {
                continue;
            }
            $currency = $withMethod->getCurrency()->getIsoCode();
            $options[] = [
                'id' => $method->getId(),
                'label' => self::methodName($method),
                'amount' => self::decimal($methodCart->getDeliveries()->getShippingCosts()->sum()->getTotalPrice(), $currency),
            ];
            $priced[$method->getId()] = [$methodCart, $withMethod];
        }
        if ($options === []) {
            return ['quote' => $this->summary($calculated, $context, []), 'ships' => true, 'cart' => $calculated, 'shippingMethodId' => null];
        }

        // The method asked for, else the shopper's own when it is offered here, else the first.
        $picked = isset($priced[$shippingMethodId]) ? $shippingMethodId
            : (isset($priced[$shopper->getShippingMethod()->getId()]) ? $shopper->getShippingMethod()->getId() : $options[0]['id']);
        usort($options, static fn (array $a, array $b): int => ($b['id'] === $picked) <=> ($a['id'] === $picked));
        [$pickedCart, $pickedContext] = $priced[$picked];

        return ['quote' => $this->summary($pickedCart, $pickedContext, $options), 'ships' => true, 'cart' => $pickedCart, 'shippingMethodId' => $picked];
    }

    /**
     * The shopper's context, shipping to the sheet's country and state.
     *
     * @param array{country: CountryEntity, stateId: ?string}|null $location
     * @param array<string, string> $options more of Shopware's context options (addresses)
     */
    public function context(SalesChannelContext $shopper, ?array $location, ?string $shippingMethodId, ?string $token = null, array $options = []): SalesChannelContext
    {
        $method = $this->availability->paymentMethod($shopper);
        $options += array_filter([
            SalesChannelContextService::LANGUAGE_ID => $shopper->getLanguageId(),
            SalesChannelContextService::CURRENCY_ID => $shopper->getCurrencyId(),
            SalesChannelContextService::DOMAIN_ID => $shopper->getDomainId(),
            SalesChannelContextService::PAYMENT_METHOD_ID => $method?->getId(),
            SalesChannelContextService::SHIPPING_METHOD_ID => $shippingMethodId,
            SalesChannelContextService::CUSTOMER_ID => $shopper->getCustomer()?->getId(),
        ], static fn (?string $value): bool => $value !== null && $value !== '');
        if ($location !== null && $shopper->getCustomer() === null) {
            $options[SalesChannelContextService::COUNTRY_ID] = $location['country']->getId();
            if ($location['stateId'] !== null) {
                $options[SalesChannelContextService::COUNTRY_STATE_ID] = $location['stateId'];
            }
        }
        $context = $this->contextFactory->create($token ?? Random::getAlphanumericString(32), $shopper->getSalesChannelId(), $options);
        if ($location !== null && $shopper->getCustomer() !== null && !isset($options[SalesChannelContextService::SHIPPING_ADDRESS_ID])) {
            // A customer's context ships to their own address; the sheet's may be elsewhere.
            $state = $location['stateId'] !== null ? $location['country']->getStates()?->get($location['stateId']) : null;
            $context->assign(['shippingLocation' => new ShippingLocation($location['country'], $state, null)]);
        }

        return $context;
    }

    /** @throws ExpressRefused */
    public static function assertBuyable(Cart $cart): void
    {
        if ($cart->getLineItems()->count() === 0) {
            throw new ExpressRefused('payCom.express.empty', 'There is nothing to buy.');
        }
        foreach ($cart->getErrors() as $error) {
            if ($error->isPersistent() && $error->blockOrder() && !$error instanceof ShippingMethodBlockedError) {
                throw new ExpressRefused('payCom.express.checkCart', 'Please check your cart first.');
            }
        }
    }

    /**
     * @param list<array{id: string, label: string, amount: string}> $options
     * @return array{total: array{amount: string, label: string}, lineItems: list<array{label: string, amount: string, kind: string}>, shippingOptions: list<array{id: string, label: string, amount: string}>}
     */
    private function summary(Cart $cart, SalesChannelContext $context, array $options): array
    {
        $currency = $context->getCurrency()->getIsoCode();
        $price = $cart->getPrice();
        $goods = $cart->getLineItems()->filterGoods()->getPrices()->sum()->getTotalPrice();
        $shipping = $cart->getDeliveries()->getShippingCosts()->sum()->getTotalPrice();
        $lines = [['label' => $this->label('items', 'Items'), 'amount' => self::decimal($goods, $currency), 'kind' => 'subtotal']];
        $other = $price->getPositionPrice() - $goods;
        if (abs($other) >= 0.005) {
            $lines[] = ['label' => $this->label('discount', 'Discount'), 'amount' => self::decimal($other, $currency), 'kind' => $other < 0 ? 'discount' : 'item'];
        }
        if ($cart->getDeliveries()->count() > 0) {
            $lines[] = ['label' => $this->label('shipping', 'Shipping'), 'amount' => self::decimal($shipping, $currency), 'kind' => 'shipping'];
        }
        if ($price->getTaxStatus() === CartPrice::TAX_STATE_NET) {
            $lines[] = ['label' => $this->label('tax', 'Tax'), 'amount' => self::decimal($price->getCalculatedTaxes()->getAmount(), $currency), 'kind' => 'tax'];
        }
        $shop = trim((string) ($context->getSalesChannel()->getTranslation('name') ?? $context->getSalesChannel()->getName()));

        return [
            'total' => ['amount' => self::decimal($price->getTotalPrice(), $currency), 'label' => $shop !== '' ? $shop : $this->label('total', 'Total')],
            'lineItems' => $lines,
            'shippingOptions' => $options,
        ];
    }

    private function label(string $key, string $fallback): string
    {
        $text = $this->translator->trans('payCom.express.' . $key);

        return $text !== '' && $text !== 'payCom.express.' . $key ? $text : $fallback;
    }

    private static function methodName(ShippingMethodEntity $method): string
    {
        $name = $method->getTranslation('name');

        return \is_string($name) && $name !== '' ? $name : (string) $method->getName();
    }

    /** A cart amount as the sheet wants it ('12.50', '-5.00' for a discount), in the currency's minor units. */
    public static function decimal(float $amount, string $currency): string
    {
        $minor = Money::roundToMinorUnits(\sprintf('%.6F', abs($amount)), $currency);

        return Money::fromMinorUnits($amount < 0 ? -$minor : $minor, $currency);
    }
}

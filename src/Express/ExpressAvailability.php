<?php

declare(strict_types=1);

namespace PayCom\Shopware\Express;

use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Where the express buttons show: the place is on in the settings, the sales channel has a key and
 * offers Pay.com, and the shop asks for nothing a wallet sheet can't give. A guest's order needs a
 * guest account, and Shopware's registration (guests too) asks for what its settings require: so the
 * buttons stay away from guests where registering asks for a data protection checkbox, a double
 * opt-in email or a birthday first. A signed-in customer's order needs none of these: Shopware checks
 * the birthday only when an account is registered or its profile changed, never when an order is
 * placed. From everyone where an address needs an additional line (the wallet's addresses go into the
 * order, and into a signed-in customer's address book).
 */
class ExpressAvailability
{
    public const PRODUCT = 'product';

    public const CART = 'cart';

    public const OFF_CANVAS = 'offCanvas';

    /**
     * The top of the checkout, above the shopper's details: the sign-in and registration step for
     * shoppers who aren't signed in, and the top of the confirm page, whose payment form pays the
     * same session.
     */
    public const CHECKOUT = 'checkout';

    public const PLACES = [self::PRODUCT, self::CART, self::OFF_CANVAS, self::CHECKOUT];

    private const REGISTRATION = 'core.loginRegistration.';

    /** @var array<string, PaymentMethodEntity|false> */
    private array $methods = [];

    /**
     * @param EntityRepository<PaymentMethodCollection> $paymentMethodRepository
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly ClientFactory $clients,
        private readonly SystemConfigService $systemConfig,
        private readonly EntityRepository $paymentMethodRepository,
    ) {
    }

    public function enabled(string $place, SalesChannelContext $context): bool
    {
        $salesChannelId = $context->getSalesChannelId();
        if (!\in_array($place, self::PLACES, true)
            || !$this->settings->express($place, $salesChannelId)
            || !$this->clients->available($salesChannelId)
        ) {
            return false;
        }
        $method = $this->paymentMethod($context);
        if ($method === null || !\in_array($method->getId(), $context->getSalesChannel()->getPaymentMethodIds() ?? [], true)) {
            return false;
        }
        foreach (['additionalAddressField1', 'additionalAddressField2'] as $field) {
            if ($this->flag('show' . ucfirst($field), $salesChannelId) && $this->flag($field . 'Required', $salesChannelId)) {
                return false;
            }
        }
        // Only a guest is registered here (ExpressBuyer, through Shopware's registration).
        if ($context->getCustomer() === null
            && ($this->flag('requireDataProtectionCheckbox', $salesChannelId)
                || $this->flag('doubleOptInGuestOrder', $salesChannelId)
                || ($this->flag('showBirthdayField', $salesChannelId) && $this->flag('birthdayFieldRequired', $salesChannelId)))
        ) {
            return false;
        }

        return true;
    }

    /** The sheet asks for a phone number where the shop's addresses need one. */
    public function asksPhone(string $salesChannelId): bool
    {
        return $this->flag('showPhoneNumberField', $salesChannelId) && $this->flag('phoneNumberFieldRequired', $salesChannelId);
    }

    /**
     * Pay.com's main payment method (the card's), if it is active: express orders are paid with it,
     * whichever wallet's sheet the buyer approved.
     */
    public function paymentMethod(SalesChannelContext $context): ?PaymentMethodEntity
    {
        $key = $context->getSalesChannelId();
        if (!isset($this->methods[$key])) {
            $criteria = (new Criteria())
                ->addFilter(new EqualsFilter('technicalName', PaymentMethodInstaller::TECHNICAL_NAME))
                ->addFilter(new EqualsFilter('active', true));
            $this->methods[$key] = $this->paymentMethodRepository->search($criteria, $context->getContext())->getEntities()->first() ?? false;
        }

        return $this->methods[$key] ?: null;
    }

    /** Whether the cart's rules allow Pay.com's payment method (its availability rule, if it has one). */
    public function allowedFor(SalesChannelContext $context): bool
    {
        $method = $this->paymentMethod($context);
        $rule = $method?->getAvailabilityRuleId();

        return $method !== null && ($rule === null || \in_array($rule, $context->getRuleIds(), true));
    }

    private function flag(string $name, string $salesChannelId): bool
    {
        return $this->systemConfig->getBool(self::REGISTRATION . $name, $salesChannelId);
    }
}

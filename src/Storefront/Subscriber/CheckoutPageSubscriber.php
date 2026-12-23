<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Subscriber;

use PayCom\Shopware\Vendor\Commerce\Checkout\PaymentMethods;
use PayCom\Shopware\Api\ClientFactory;
use PayCom\Shopware\Checkout\PaymentOptions;
use PayCom\Shopware\Config\Settings;
use PayCom\Shopware\Installer\PaymentMethodInstaller;
use PayCom\Shopware\Storefront\CheckoutConfig;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Pay.com's payment methods on the confirm and "complete payment" pages: none when the sales
 * channel has no key for the environment it pays in (the settings page says why); otherwise those
 * PaymentOptions shows. Gives the confirm page's script its options: the payment form for the
 * picked Pay.com method, or, with another method picked, only the options (the script asks the
 * cart's session which Pay.com methods to keep in the list).
 *
 * With each method an option of its own, the main method is the card's: it shows as "Credit or
 * debit card" unless the merchant renamed it.
 */
class CheckoutPageSubscriber implements EventSubscriberInterface
{
    /** The main method's name as the plugin installs it. */
    private const INSTALLED_NAME = 'Pay.com';

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly CheckoutConfig $config,
        private readonly PaymentOptions $options,
        private readonly Settings $settings,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutConfirmPageLoadedEvent::class => 'onConfirm',
            AccountEditOrderPageLoadedEvent::class => 'onEditOrder',
        ];
    }

    public function onConfirm(CheckoutConfirmPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $salesChannelId = $context->getSalesChannelId();
        $page = $event->getPage();
        $methods = $this->methods($page->getPaymentMethods(), $salesChannelId);
        $page->setPaymentMethods($methods);
        $shown = PaymentOptions::types($methods);
        if ($shown === []) {
            return;
        }
        $page->addExtension('payComLogos', new ArrayStruct(self::logos($shown)));
        $picked = $context->getPaymentMethod();
        $type = PaymentMethodInstaller::typeOfMethod($picked);
        if ($type !== null) {
            // A Pay.com method the checkout doesn't show (the layout changed): the card's form, and
            // the script picks the card's option.
            $type = isset($shown[$picked->getId()]) ? $type : PaymentMethods::CARD;
            $page->addExtension('payCom', new ArrayStruct(['options' => $this->config->forCheckout($context, $type, $shown)]));

            return;
        }
        if (\count($shown) > 1) {
            $page->addExtension('payCom', new ArrayStruct(['options' => $this->config->forCheckout($context, null, $shown)]));
        }
    }

    public function onEditOrder(AccountEditOrderPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $methods = $this->methods($page->getPaymentMethods(), $event->getSalesChannelContext()->getSalesChannelId());
        $page->setPaymentMethods($methods);
        $page->addExtension('payComLogos', new ArrayStruct(self::logos(PaymentOptions::types($methods))));
    }

    /**
     * The logo of each method's own payment method (commerce-core's PaymentMethods::logoName(): the
     * plugin ships commerce-checkout's logos under /bundles/paydotcompayments/logos). Rendered by the
     * template rather than stored as Shopware media: nothing is written to the merchant's media
     * library, a plugin update brings new logos, and a logo the merchant sets on the payment method
     * wins. Not for the card's or "Other payment methods", which hold several methods.
     *
     * @param array<string, string> $types payment method id => type
     * @return array<string, string> payment method id => logo name
     */
    public static function logos(array $types): array
    {
        $logos = [];
        foreach ($types as $id => $type) {
            $logo = $type === PaymentMethods::CARD || $type === PaymentMethods::OTHER ? null : PaymentMethods::logoName($type);
            if ($logo !== null) {
                $logos[$id] = $logo;
            }
        }

        return $logos;
    }

    private function methods(PaymentMethodCollection $methods, string $salesChannelId): PaymentMethodCollection
    {
        if (!$this->clients->available($salesChannelId)) {
            return $methods->filter(static fn (PaymentMethodEntity $method): bool => PaymentMethodInstaller::typeOfMethod($method) === null);
        }
        $methods = $this->options->filter($methods, $salesChannelId);
        if (!$this->settings->separateMethods($salesChannelId)) {
            return $methods;
        }

        return new PaymentMethodCollection(array_map(function (PaymentMethodEntity $method): PaymentMethodEntity {
            if (PaymentMethodInstaller::typeOfMethod($method) !== PaymentMethods::CARD || $method->getTranslation('name') !== self::INSTALLED_NAME) {
                return $method;
            }
            $card = clone $method;
            $card->setTranslated(['name' => $this->translator->trans('payCom.checkout.cardOption')] + $card->getTranslated());

            return $card;
        }, $methods->getElements()));
    }
}

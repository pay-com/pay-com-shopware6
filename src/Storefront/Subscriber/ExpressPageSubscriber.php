<?php

declare(strict_types=1);

namespace PayCom\Shopware\Storefront\Subscriber;

use PayCom\Shopware\Express\ExpressAvailability;
use PayCom\Shopware\Storefront\CheckoutConfig;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Register\CheckoutRegisterPageLoadedEvent;
use Shopware\Storefront\Page\Page;
use Shopware\Storefront\Page\Product\ProductPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Gives product pages, the cart page, the off-canvas cart and the top of the checkout their express
 * buttons' options (page.extensions.payComExpress), where ExpressAvailability allows them.
 *
 * The top of the checkout is where Shopware asks for the shopper's details: the sign-in and
 * registration step (/checkout/register) for a shopper who isn't signed in, and above the confirm
 * page's addresses for one who is (Shopware skips the registration step then). The sheet collects
 * the details, so the buttons sit before them; on the confirm page they pay the session its payment
 * form shows.
 */
class ExpressPageSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly ExpressAvailability $availability, private readonly CheckoutConfig $config)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ProductPageLoadedEvent::class => 'onProduct',
            CheckoutCartPageLoadedEvent::class => 'onCart',
            OffcanvasCartPageLoadedEvent::class => 'onOffCanvas',
            CheckoutRegisterPageLoadedEvent::class => 'onRegister',
            CheckoutConfirmPageLoadedEvent::class => 'onConfirm',
        ];
    }

    public function onProduct(ProductPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $product = $event->getPage()->getProduct();
        if ($this->availability->enabled(ExpressAvailability::PRODUCT, $context)) {
            $event->getPage()->addExtension('payComExpress', new ArrayStruct([
                'place' => ExpressAvailability::PRODUCT,
                'options' => $this->config->forExpress($context, ExpressAvailability::PRODUCT, $product->getId()),
            ]));
        }
    }

    public function onCart(CheckoutCartPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $page = $event->getPage();
        if ($page->getCart()->getLineItems()->count() > 0 && $this->availability->enabled(ExpressAvailability::CART, $context)) {
            $page->addExtension('payComExpress', new ArrayStruct([
                'place' => ExpressAvailability::CART,
                'options' => $this->config->forExpress($context, ExpressAvailability::CART),
            ]));
        }
    }

    public function onOffCanvas(OffcanvasCartPageLoadedEvent $event): void
    {
        $context = $event->getSalesChannelContext();
        $page = $event->getPage();
        if ($page->getCart()->getLineItems()->count() > 0 && $this->availability->enabled(ExpressAvailability::OFF_CANVAS, $context)) {
            $page->addExtension('payComExpress', new ArrayStruct([
                'place' => ExpressAvailability::OFF_CANVAS,
                'options' => $this->config->forExpress($context, ExpressAvailability::OFF_CANVAS),
            ]));
        }
    }

    public function onRegister(CheckoutRegisterPageLoadedEvent $event): void
    {
        $this->atCheckout($event->getPage(), $event->getPage()->getCart(), $event->getSalesChannelContext(), 'register');
    }

    public function onConfirm(CheckoutConfirmPageLoadedEvent $event): void
    {
        $this->atCheckout($event->getPage(), $event->getPage()->getCart(), $event->getSalesChannelContext(), 'confirm');
    }

    /** @param string $step 'register' or 'confirm' */
    private function atCheckout(Page $page, Cart $cart, SalesChannelContext $context, string $step): void
    {
        if ($cart->getLineItems()->count() === 0 || $cart->getPrice()->getTotalPrice() <= 0 || !$this->availability->enabled(ExpressAvailability::CHECKOUT, $context)) {
            return;
        }
        $page->addExtension('payComExpress', new ArrayStruct([
            'place' => ExpressAvailability::CHECKOUT,
            'step' => $step,
            'options' => $this->config->forExpress($context, ExpressAvailability::CHECKOUT),
        ]));
    }
}

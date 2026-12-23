<?php

declare(strict_types=1);

namespace PayCom\Shopware\Checkout;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Whether a cart starts a subscription (Shopware's commercial Subscriptions): renewals charge the
 * card of its first order, so that order's session must save the card from the start. Known by names
 * only, since the extension may not be installed: a subscription's own checkout has the context
 * extension "subscription", and in a shared cart its line items name their plan.
 */
final class SubscriptionCart
{
    public static function in(Cart $cart, SalesChannelContext $context): bool
    {
        if ($context->hasExtension('subscription')) {
            return true;
        }
        foreach ($cart->getLineItems()->getFlat() as $item) {
            if (\is_string($item->getPayload()['subscriptionPlan'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}

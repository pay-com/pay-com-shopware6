# Pay.com Payments for Shopware 6

Take cards, Apple Pay, Google Pay, PayPal, bank payments and the other payment methods of your Pay.com account in
Shopware's Storefront, and in headless storefronts through the Store API. Card details are entered in frames hosted by
Pay.com and never reach your server.

Shopware creates and validates the order before the customer pays. Your shop then confirms the payment with Pay.com,
server to server, before it marks the payment paid.

## Requirements

| | Version |
|---|---|
| Shopware | 6.6.10 or later, or 6.7 |
| PHP | 8.2, 8.3, 8.4 or 8.5, with the `sodium` extension |

You also need a [Pay.com](https://pay.com) account, and HTTPS on the shop to take live payments. The shop must run
Shopware's message queue and scheduled tasks.

## Install

Upload the zip:

1. Download `pay-com-shopware6-payments-1.0.0.zip` from the
   [latest release](https://github.com/pay-com/pay-com-shopware6/releases/latest).
2. In the administration, go to **Extensions** → **My extensions** → **Upload extension** and upload the file.
3. Install and activate **Pay.com Payments**.

Or install it with Composer:

```bash
composer config repositories.pay-com-shopware6 vcs https://github.com/pay-com/pay-com-shopware6
composer require pay-com/shopware6-payments:^1.0
bin/console plugin:refresh
bin/console plugin:install --activate PayDotComPayments
bin/console cache:clear
```

To update, upload the new version's zip, or run `composer update pay-com/shopware6-payments`. Then update the plugin
under **My extensions** or with `bin/console plugin:update PayDotComPayments`.

## Set up

### 1. Add Pay.com to your sales channels

In each sales channel, add **Pay.com** to the payment methods. The checkout offers it once the sales channel has a key.

### 2. Create API keys

In the [Pay.com dashboard](https://dashboard.pay.com), go to **Developers** → **API keys** and create one key per
environment. A sandbox key starts with `sk-pay-com-sandbox-`, a live key with `sk-pay-com-live-`.

- Create the key for one workspace. A live key for several workspaces doesn't work with the plugin.
- A live key also needs network access: allow the public IP addresses your shop's server sends requests from.
- Give the key these permissions:

| Resource | Level |
|---|---|
| Payment sessions, Setup sessions | Write |
| Charges | Read, or Write if you sell subscriptions |
| Holds, Refunds | Write |
| Payment methods, Payment method domains | Write |
| Customers, Merchants, Configuration sets | Read |

Pay.com shows the full key once, when you create it.

### 3. Enter the keys

Go to **Settings** → **Extensions** → **Pay.com**. On the **Sandbox** card, click **Enter an API key instead**, paste
the sandbox key into **API key** and click **Check and save the key**. Do the same with the live key on the **Live**
card.

### 4. Add the webhook

In the Pay.com dashboard, add a webhook endpoint for each environment, with the URL shown on that environment's card.
The two URLs differ. Subscribe the endpoint to these events:

```text
payment_session.completed
payment_session.failed
charge.succeeded
charge.failed
charge.pending
charge.refunded
hold.requires_capture
hold.succeeded
hold.captured
hold.failed
hold.canceled
refund.succeeded
refund.failed
```

Paste the endpoint's signing secret into **Webhook signing secret** on the card and click **Save the secret**.

### 5. Run the queue and the scheduled tasks

The plugin processes webhooks in Shopware's message queue and checks open payments in a scheduled task. If the shop
doesn't run both yet, start them on the server:

```bash
bin/console messenger:consume async low_priority --time-limit=3600
bin/console scheduled-task:run --time-limit=3600
```

### 6. Test, then go live

**Sandbox mode** is on after installation. Place an order with a [test card](https://docs.pay.com/get-started/test-your-integration/test-cards) and check that its payment becomes
**Paid**. To take real payments, turn **Sandbox mode** off. That needs a live key and HTTPS.

## Settings

All settings are under **Settings** → **Extensions** → **Pay.com**. Choose **All Sales Channels** at the top to set the
defaults, or one sales channel to give it settings and a Pay.com account of its own. A sales channel inherits what it
doesn't set.

| Setting | Default | What it does |
|---|---|---|
| Live, Sandbox | | The API key and webhook signing secret of each environment, and its webhook URL. **Disconnect** removes the key from the shop. Delete it in the Pay.com dashboard too. |
| Sandbox mode | On | Takes test payments with the sandbox key. Off takes real payments with the live key. |
| Capture | Capture when the order is paid | **Authorize only, capture later** reserves the amount at checkout. See [Authorize and capture](#authorize-and-capture). |
| Capture when the order ships | Off | With **Authorize only, capture later**. Captures when the delivery becomes **Shipped**. |
| Reference prefix | Empty | Put before the order number in the Pay.com dashboard. Use a different prefix for each shop on the same Pay.com account. |
| Payment form | Card fields and the shop's list of methods | The other choice is **Pay.com's drop-in**, Pay.com's own form with every method in it. |
| Payment methods at checkout | Each payment method is its own option | With card fields. The other choice lists all methods inside one option. |
| Offer Apple Pay and Google Pay as payment methods | On | With card fields. Lists the wallets among the payment methods. |
| Saved cards | On | Customers with an account save cards and pay with them later. |
| Apple Pay and Google Pay on product pages, on the cart page, in the off-canvas cart, and at the top of the checkout | On | [Express checkout](#express-checkout) buttons, one setting for each place. |
| Headless return page | Empty | The page of a headless storefront that customers come back to after paying. See [Store API](#store-api). |
| Debug log | Off | Writes what the plugin does to `var/log/pay_com_*.log`. Warnings and errors are always written. Keys, secrets and card data are never logged. |

The page also has:

- **Your payment methods**: the methods your Pay.com account offers in each environment. They are read when you save a
  key and once a day. **Refresh** reads them now.
- **Apple Pay domain**: whether the sales channel's domain is registered for Apple Pay, and the button that registers
  it.

When you replace a webhook secret, the old one works for 24 more hours, so events already on their way are still
accepted.

### Environment variables

Set these in `.env` or in the server's environment:

| Variable | What it does |
|---|---|
| `PAY_COM_SECRET_KEY` | The secret that API keys and webhook secrets are encrypted with. Without it, the plugin uses `APP_SECRET`. If the value changes, enter the keys and secrets again. |
| `PAY_COM_PUBLIC_URL` | The address Pay.com sends webhooks to, when it isn't `APP_URL`. For example, when the shop is behind a proxy. |

## Checkout

With the default settings, the plugin adds a Shopware payment method for the card, Apple Pay, Google Pay and each other
method of your Pay.com account. The checkout shows a method only when Pay.com offers it for the order's amount,
currency and country, and a wallet only when the customer's browser supports it. Methods without a payment method of
their own are under **Other payment methods**.

- Rename, reorder or turn off methods under **Settings** → **Payment methods**, and choose the methods of each sales
  channel in the sales channel. The plugin keeps your choices when it reads your account's methods again.
- A method that your Pay.com account no longer offers is turned off, not deleted, so its orders can still be refunded.
- Methods that need more details, such as a bank or a BLIK code, show those inputs at checkout.
- Methods that finish on the provider's site take the customer there and back.
- For Apple Pay and Google Pay, the wallet's button replaces **Submit order** and pays with the details entered at
  checkout.
- A failed payment keeps the order. The customer can pay it again on the same page, or later from the order in their
  account.

If card fields can't be used for an order, the checkout shows Pay.com's drop-in instead.

### Express checkout

Apple Pay and Google Pay buttons let customers pay without filling in the checkout. The wallet provides the email, phone
and addresses. Shopware calculates shipping and tax for the address and validates the order as usual.

- On a product page, the button buys the selected variant and quantity. The customer's cart stays as it was.
- On the cart page, in the off-canvas cart and at the top of the checkout, it buys the whole cart.
- A guest gets a guest account, as in Shopware's guest checkout. For a signed-in customer, the wallet's addresses are
  added to the address book.

The buttons are hidden for carts with a subscription, and when the shop requires something a wallet doesn't provide: an
additional address line, or for guests a birthday, a data protection checkbox or double opt-in. Your terms and
conditions are linked below the buttons.

### Apple Pay domain

Apple Pay works only on domains registered with Apple. Under **Apple Pay domain**, choose the sales channel and click
**Register domain** in each environment you use. The Storefront serves the file Apple checks at
`/.well-known/apple-developer-merchantid-domain-association`. The shop must be on HTTPS at the root of its domain.

## Saved cards

Customers with an account can save a card under **Saved cards** in their account, or while paying with Pay.com's drop-in,
and pay with it later. With card fields, a card is saved at checkout only when the cart contains a subscription.

Pay.com stores the card. Your shop stores its brand, last four digits, expiry date and an ID that works only with your
Pay.com account. Deleting a card in the account also deletes it at Pay.com.

## Subscriptions

The plugin supports renewals of Shopware's Subscriptions extension, which is part of Shopware's commercial plans. The
card is saved with the first order, and each renewal is charged to it without the customer. If you sell subscriptions,
the API key needs the **Charges** permission at the **Write** level. Subscriptions are paid by card.

## Orders

### Payment status

| Payment | Status of the order's payment |
|---|---|
| Order placed, not paid yet | **Open** |
| Paid | **Paid** |
| Authorized, not captured | **Authorized** |
| Waiting for funds, such as a bank debit | **In Progress**. Don't ship yet. |
| Failed | **Failed**. The customer can pay the order again. |
| Needs your review | **Unconfirmed**, with the reason on the order's **Pay.com** card |
| Disputed after it was paid | **Chargeback** |
| Refunded | **Refunded** or **Refunded (partially)** |

Your shop learns the result when the customer returns, from the webhook, and from a check every 15 minutes. An order
is settled even when the customer closes the browser after paying.

A payment that completes after it was marked failed reopens the order's payment. If the order was cancelled, the payment
is refunded.

### The Pay.com card

The order page in the administration has a **Pay.com** card with the payment, its state, notes and these actions:

| Action | What it does |
|---|---|
| Capture | Captures an authorized payment. |
| Cancel authorization | Gives the reserved amount back to the customer. |
| Refund | Refunds all or part of the payment. |
| Accept payment, Deny payment | Decide a payment that needs review. |

### Authorize and capture

With **Capture** set to **Authorize only, capture later**, the amount is reserved and the payment is **Authorized**.

- Capture it with **Capture** on the order, or by setting the delivery to **Shipped** when **Capture when the order
  ships** is on. A capture on shipping that fails leaves a note on the order and is tried again every hour.
- Cancelling the order releases the authorization.
- Capture within seven days. After that the authorization expires and the payment is cancelled.

### Refunds

Refund from the order's **Pay.com** card, or with Shopware's refund API, which return management uses. Refunds can be
full or partial. A refund made in the Pay.com dashboard is added to the order. If a bank rejects a refund, the order's
card says so and you can refund again.

### Payments to review

A payment is held for review when the amount or currency paid doesn't match the order, or when it is disputed. Check it
in the Pay.com dashboard. **Accept payment** keeps it. **Deny payment**, or cancelling the order, returns the money.

## Store API

Headless storefronts, such as Shopware Frontends, take payments through these routes. Send the usual `sw-access-key` and
`sw-context-token` headers.

| Route | Body | Answer |
|---|---|---|
| `POST /store-api/pay-com/session` | | `sessionId`, `clientSecret`, `sdkUrl`, `paymentForm`, `separateMethods`, `walletsInList`, `methods`, `savedCards`. For a cart that costs nothing: `nothingToPay`. |
| `POST /store-api/pay-com/attach` | `orderId`, `sessionId`, `savedCardId` (optional) | `ready` with `orderId`, `returnUrl` and `source`; `remount` with a new session to show; or `paid`. |
| `POST /store-api/pay-com/status` | `token` | `orderId`, and `status`: `paid`, `processing`, `pending`, `failed` or `checking` |
| `GET /store-api/pay-com/saved-cards` | | `cards`, each with `id`, `brand`, `last4`, `expMonth` and `expYear` |
| `DELETE /store-api/pay-com/saved-cards/{id}` | | `deleted` |
| `POST /store-api/pay-com/saved-cards/setup` | | A session to add a card on, with `sdkUrl` |
| `POST /store-api/pay-com/saved-cards/save` | `sessionId` | `saved` and `cards` |
| `POST /store-api/pay-com/express/start` | | `sessionId`, `clientSecret`, `sdkUrl`, `quote`, and `request`: what the wallet has to ask for |
| `POST /store-api/pay-com/express/quote` | `address`, `shippingOptionId` (both optional) | The cart's price at that address, with the shipping methods |
| `POST /store-api/pay-com/express/order` | `sessionId`, `payer`, `shippingOptionId` | `ready`, `paid` or `retry`, with `orderId`, `returnUrl` and, for a new guest, `contextToken` |

Errors have an `error` message for the customer. The saved card routes need a customer with an account.

### Take a payment

1. When the customer reaches the payment step, call `/session` and show the payment form on the session it returns, with
   [Pay.com.js](https://docs.pay.com/payments), loaded from `sdkUrl`. The customer must be signed in or registered as a guest.
2. When they place the order, call Shopware's `POST /store-api/checkout/order`, then `/attach` with the order's ID and
   the session's ID. This sets the session to the order's exact total. You don't need Shopware's `handle-payment`.
3. On `ready`, pay with the form, then send the customer to `returnUrl`. On `remount`, show the form on the new session.
   A `409` means that a payment for the order is still being processed: don't ask for another one.
4. `returnUrl` is your **Headless return page** with `?t=<token>`. There, call `/status` with the token and show the
   result. For `processing`, show the order and tell the customer that they don't need to pay again. For `checking`, ask
   again after a few seconds.

Shopware's `/store-api/payment-method` lists every active payment method. Show only the Pay.com methods that `methods`
names. A saved card is paid with the card's payment method.

After an express order from a guest, use the returned `contextToken` for all further calls. A `409` with `restart` means
that the session expired: call `/express/start` again.

## Data and external services

| Host | Used for |
|---|---|
| `js.pay.com`, and `js.staging.pay.com` in sandbox mode | The checkout loads Pay.com's JavaScript and payment frames. Your server downloads Apple's domain file from here at most once a day. |
| `api.pay.com`, and `api.sandbox.pay.com` in sandbox mode | Your server creates, confirms, captures and refunds payments, manages saved cards and registers your Apple Pay domain. |

Your server sends Pay.com the order's amount, currency and number, the billing and shipping details, and a random ID
for the customer.

If your site has a Content Security Policy, allow these hosts. The wallets and Click to Pay load their own scripts.

| Directive | Hosts |
|---|---|
| `script-src` | `*.pay.com`, `pay.google.com`, `applepay.cdn-apple.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `www.paypalobjects.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com` |
| `frame-src` | `*.pay.com`, `pay.google.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com`, `src.mastercard.com`, `sandbox.src.mastercard.com`, `vts.auth.visa.com`, `sbx.vts.auth.visa.com`, `embed.lottiefiles.com` |
| `connect-src` | `*.pay.com`, `pay.google.com`, `google.com`, `www.paypal.com`, `www.sandbox.paypal.com`, `secure.checkout.visa.com`, `sandbox.secure.checkout.visa.com`, `src.mastercard.com`, `sandbox.src.mastercard.com` |
| `img-src` | `*.pay.com`, `www.gstatic.com`, `www.paypalobjects.com`, `t.paypal.com`, `assets.mastercard.com`, `*.assets.mastercard.com` |
| `form-action` | `*.pay.com` |

See Pay.com's [privacy policy](https://pay.com/legal/privacy-policy).

## Troubleshooting

| Problem | What to check |
|---|---|
| Pay.com doesn't show at checkout | The sales channel has **Pay.com** among its payment methods, and the environment that **Sandbox mode** selects has a key. The top of the settings page says which key is missing. |
| A key isn't accepted | The key matches the environment and is for one workspace. For a live key, your server's IP address is allowed. |
| A payment method is missing | It is turned on in the Pay.com dashboard, active under **Settings** → **Payment methods**, assigned to the sales channel, and available for the order's currency, country and amount. Click **Refresh** under **Your payment methods**. |
| Apple Pay doesn't show | The domain is registered in the current environment, the page is on HTTPS, and the browser supports Apple Pay. |
| Orders are paid only after some minutes | The webhook's URL, events and signing secret, and that the message queue runs. |
| Payments stay **Open** after a payment | The scheduled tasks run: `bin/console scheduled-task:list` shows `pay_com.reconcile`. |
| "Too many payment attempts" | A customer started more than 20 payment sessions in 15 minutes. |

Turn on **Debug log** and look in `var/log/pay_com_*.log` for details.

## Uninstall

When you uninstall the plugin, Shopware asks whether to remove its data. If you do, its settings, keys, saved cards and
payment records are deleted, and older orders can be refunded only in the Pay.com dashboard. Orders and payment methods
themselves stay. Delete the API key and the webhook endpoint in the Pay.com dashboard as well.

## Support

- [Documentation](https://docs.pay.com/payments/plugins/shopware)
- Contact Pay.com support from your [dashboard](https://dashboard.pay.com). Don't post API keys or customer data in
  GitHub issues.

## License

[MIT](LICENSE)

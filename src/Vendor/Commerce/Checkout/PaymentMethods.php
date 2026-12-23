<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

/**
 * The Pay.com SDK's payment method types, as a shop's checkout lists them: the card, the
 * wallets (paid with their own button), each other method as an option of its own, and "other"
 * for what a session offers beyond those.
 */
final class PaymentMethods
{
    public const CARD = 'card';
    public const APPLE_PAY = 'applepay';
    public const GOOGLE_PAY = 'googlepay';
    /** Paid with their own button, never with the shop's Place order. */
    public const WALLETS = [self::APPLE_PAY, self::GOOGLE_PAY];
    /** The option for the session's methods that have no option of their own. */
    public const OTHER = 'other';
    /**
     * Each method's name, for an option's default title. Brand names stay as the brand writes
     * them; a platform translates the generic ones ("Bank account") itself.
     */
    public const NAMES = ['card' => 'Card', 'applepay' => 'Apple Pay', 'googlepay' => 'Google Pay', 'paypal' => 'PayPal', 'paypal_bnpl' => 'PayPal Pay Later', 'venmo' => 'Venmo', 'amazon_pay' => 'Amazon Pay', 'cashapp' => 'Cash App Pay', 'revolut' => 'Revolut Pay', 'alipay' => 'Alipay', 'klarna' => 'Klarna', 'afterpay' => 'Afterpay', 'clearpay' => 'Clearpay', 'zip' => 'Zip', 'skrill' => 'Skrill', 'neteller' => 'Neteller', 'paysafecard' => 'paysafecard', 'crypto' => 'Crypto', 'vyne' => 'Vyne', 'aircash' => 'Aircash', 'abon' => 'Abon', 'blik' => 'BLIK', 'bancontact' => 'Bancontact', 'interac' => 'Interac', 'jeton' => 'Jeton', 'fonix' => 'Fonix', 'trustly' => 'Trustly', 'mobile' => 'Pay by mobile', 'bank_account' => 'Bank account', 'us_bank_account' => 'US bank account', 'au_bank_account' => 'Australian bank account', 'pay_by_bank' => 'Pay by bank', 'giropay' => 'giropay', 'okto_cash' => 'OKTO Cash', 'okto_wallet' => 'OKTO Wallet', 'eps' => 'EPS', 'neosurf' => 'Neosurf', 'paynearme' => 'PayNearMe', 'aeropay' => 'Aeropay', 'mybank' => 'MyBank', 'bancomatpay' => 'Bancomat Pay', 'satispay' => 'Satispay', 'kakao_pay' => 'Kakao Pay', 'naver_pay' => 'Naver Pay', 'volt' => 'Volt', 'upi' => 'UPI', 'bizum' => 'Bizum', 'pix' => 'Pix', 'other' => 'Other payment methods'];
    /**
     * The logos the shops ship (commerce-checkout's logos/<name>.svg, named like Pay.com's icon
     * set): each platform's build copies the folder. commerce-checkout's LOGO_NAMES; a test keeps them
     * the same as the folder.
     */
    public const LOGO_NAMES = ['abon', 'aeropay', 'afterpay', 'aircash', 'alipay', 'amazon_pay', 'amex', 'applepay', 'au_bank_account', 'bancomatpay', 'bancontact', 'bank_account', 'bizum', 'blik', 'cashapp', 'clearpay', 'click_to_pay', 'crypto', 'diners', 'discover', 'eps', 'fonix', 'giropay', 'googlepay', 'ideal', 'interac', 'jcb', 'jeton', 'kakao_pay', 'klarna', 'maestro', 'mastercard', 'mybank', 'naver_pay', 'neosurf', 'netbanking', 'neteller', 'okto_cash', 'okto_wallet', 'paynearme', 'paypal', 'paysafecard', 'paysafecash', 'pix', 'rapidtransfer', 'revolut', 'satispay', 'sepa', 'skrill', 'trustly', 'unionpay', 'upi', 'us_bank_account', 'venmo', 'visa', 'vyne', 'zimpler', 'zip'];
    /** Method types whose logo has another name (commerce-checkout's LOGO_ALIASES). */
    public const LOGO_ALIASES = ['paypal_bnpl' => 'paypal', 'paypal_billing_agreement' => 'paypal', 'cash_app' => 'cashapp', 'kakaopay' => 'kakao_pay', 'naverpay' => 'naver_pay', 'american_express' => 'amex', 'americanexpress' => 'amex', 'dinersclub' => 'diners'];
    /** A method's logo file name without ".svg", or null when the shops ship none for it. */
    public static function logoName(string $type): ?string
    {
        foreach ([$type, self::LOGO_ALIASES[$type] ?? ''] as $name) {
            if ($name !== '' && \in_array($name, self::LOGO_NAMES, \true)) {
                return $name;
            }
        }
        return null;
    }
    /** A method type as the API and the SDK write it: lower case, digits and underscores. */
    public static function isType(string $type): bool
    {
        return preg_match('/^[a-z0-9_]{1,40}$/', $type) === 1;
    }
    public static function isWallet(string $type): bool
    {
        return \in_array($type, self::WALLETS, \true);
    }
    /** A method's name: the catalog's, else its type in words ("new_method" → "New Method"). */
    public static function name(string $type): string
    {
        return self::NAMES[$type] ?? ucwords(str_replace('_', ' ', $type));
    }
    /**
     * The types that get a payment option of their own, in order, each once: well-formed, never
     * the card's (the shop's main option) or OTHER.
     *
     * @param mixed[] $types
     * @return string[]
     */
    public static function optionTypes(array $types): array
    {
        $options = [];
        foreach ($types as $type) {
            if (\is_string($type) && self::isType($type) && $type !== self::CARD && $type !== self::OTHER) {
                $options[$type] = \true;
            }
        }
        return array_keys($options);
    }
}

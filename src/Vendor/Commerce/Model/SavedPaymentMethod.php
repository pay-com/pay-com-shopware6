<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Model;

/**
 * A payment method Pay.com keeps for a customer (pm_…), as a shop shows it: brand, last four
 * digits and expiry. Never the card number. Built from a session's or a charge's
 * payment_method and payment_method_details, or from GET /payment_methods/:id.
 */
final class SavedPaymentMethod
{
    /** @var string pm_… */
    public $id;
    /** @var string "card", "paypal", … */
    public $type;
    /** @var string lower case: visa, mastercard, amex, discover, unionpay, jcb, diners */
    public $brand;
    /** @var string */
    public $last4;
    /** @var string "01" to "12" */
    public $expMonth;
    /** @var string four digits */
    public $expYear;
    /** @var string|null "applepay" or "googlepay" when a wallet paid with the card */
    public $wallet;
    private function __construct()
    {
    }
    /**
     * From a session's or a charge's payment_method id and payment_method_details.
     *
     * @param array<string, mixed> $details
     */
    public static function fromDetails(string $id, array $details): ?self
    {
        $card = isset($details['card']) && \is_array($details['card']) ? $details['card'] : [];
        return self::build($id, isset($details['type']) ? (string) $details['type'] : 'card', $card);
    }
    /**
     * From GET /payment_methods/:id or an item of GET /customers/:reference/payment_methods.
     *
     * @param array<string, mixed> $paymentMethod
     */
    public static function fromPaymentMethod(array $paymentMethod): ?self
    {
        $card = isset($paymentMethod['card']) && \is_array($paymentMethod['card']) ? $paymentMethod['card'] : [];
        return self::build(isset($paymentMethod['id']) ? (string) $paymentMethod['id'] : '', isset($paymentMethod['type']) ? (string) $paymentMethod['type'] : '', $card);
    }
    /** A card with everything a shop needs to show it. */
    public function isCard(): bool
    {
        return $this->type === 'card' && preg_match('/^\d{4}$/', $this->last4) === 1 && preg_match('/^(0[1-9]|1[0-2])$/', $this->expMonth) === 1 && preg_match('/^\d{4}$/', $this->expYear) === 1;
    }
    /** Saved from an Apple Pay or Google Pay payment. */
    public function isWallet(): bool
    {
        return $this->wallet !== null;
    }
    /**
     * @param array<string, mixed> $card
     */
    private static function build(string $id, string $type, array $card): ?self
    {
        if (preg_match('/^pm_[a-z0-9_]+$/i', $id) !== 1) {
            return null;
        }
        $method = new self();
        $method->id = $id;
        $method->type = $type;
        $method->brand = strtolower(self::text($card, 'brand'));
        $method->last4 = self::text($card, 'last4');
        $month = self::text($card, 'exp_month');
        $method->expMonth = preg_match('/^\d{1,2}$/', $month) === 1 ? str_pad($month, 2, '0', \STR_PAD_LEFT) : $month;
        $year = self::text($card, 'exp_year');
        $method->expYear = preg_match('/^\d{2}$/', $year) === 1 ? '20' . $year : $year;
        $wallet = isset($card['wallet']) && \is_array($card['wallet']) ? self::text($card['wallet'], 'type') : '';
        $method->wallet = $wallet !== '' ? $wallet : null;
        return $method;
    }
    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }
}

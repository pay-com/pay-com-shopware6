<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Checkout;

/**
 * Makes billing_details and shipping acceptable to the API, which refuses a whole session over one
 * field: a phone that doesn't start with a digit (or + and a digit), a country that isn't ISO 3166-1
 * alpha-2, an empty name or a null. What can't be sent is left out: a payment never fails because of
 * how a shopper wrote their phone number. The Client applies it to every request.
 */
final class ContactDetails
{
    private const FIELDS = ['billing_details', 'shipping'];
    /** A phone with fewer digits is a typo, not a number. */
    private const MIN_PHONE_DIGITS = 5;
    /** Codes shops use that ISO 3166-1 only reserves, with the country they belong to. */
    private const ALIASES = ['UK' => 'GB', 'EL' => 'GR', 'IC' => 'ES', 'EA' => 'ES', 'AC' => 'SH', 'TA' => 'SH'];
    /** ISO 3166-1 alpha-2, and Kosovo's XK. */
    private const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT' . ' BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK' . ' FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE' . ' JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ' . ' MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO' . ' RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW' . ' TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';
    /**
     * @param array<string, mixed> $params a request body
     * @return array<string, mixed>
     */
    public static function clean(array $params): array
    {
        foreach (self::FIELDS as $field) {
            if (!isset($params[$field]) || !\is_array($params[$field])) {
                continue;
            }
            $contact = self::contact($params[$field]);
            if ($contact === []) {
                unset($params[$field]);
            } else {
                $params[$field] = $contact;
            }
        }
        return $params;
    }
    /**
     * @param array<string, mixed> $params
     */
    public static function has(array $params): bool
    {
        return array_intersect(self::FIELDS, array_keys($params)) !== [];
    }
    /**
     * The request without them, for when the API refuses them anyway.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function without(array $params): array
    {
        return array_diff_key($params, array_flip(self::FIELDS));
    }
    /** The number as digits with an optional leading +, or null when there is none to send. */
    public static function phone(string $phone): ?string
    {
        $phone = trim($phone);
        // An extension isn't part of the number.
        $phone = (string) preg_replace('/(?:;?\s*(?:extension|ext|x)[\s.:=]*|#\s*)\d+\s*$/i', '', $phone);
        $international = preg_match('/^[^0-9+]*\+/', $phone) === 1;
        if ($international) {
            // "+44 (0)20 …": the (0) is only dialled inside the country.
            $phone = (string) preg_replace('/\(\s*0\s*\)/', '', $phone);
        }
        $digits = (string) preg_replace('/[^0-9]/', '', $phone);
        return \strlen($digits) >= self::MIN_PHONE_DIGITS ? ($international ? '+' : '') . $digits : null;
    }
    /** The country as the API accepts it, or null. */
    public static function country(string $country): ?string
    {
        $country = strtoupper(trim($country));
        $country = self::ALIASES[$country] ?? $country;
        return \in_array($country, explode(' ', self::COUNTRIES), \true) ? $country : null;
    }
    /**
     * @param array<string, mixed> $contact
     * @return array<string, mixed>
     */
    private static function contact(array $contact): array
    {
        $clean = [];
        foreach ($contact as $key => $value) {
            if (\is_array($value)) {
                $value = self::contact($value);
                if ($value !== []) {
                    $clean[$key] = $value;
                }
                continue;
            }
            if (\is_string($value)) {
                $value = trim($value);
                if ($key === 'phone') {
                    $value = self::phone($value);
                } elseif ($key === 'country') {
                    $value = self::country($value);
                }
            }
            if ($value !== null && $value !== '') {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }
}

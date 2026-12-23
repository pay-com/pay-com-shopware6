<?php

declare(strict_types=1);

namespace PayCom\Shopware\Express;

use PayCom\Shopware\Checkout\CartSessionStore;
use PayCom\Shopware\Support\Logger;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractRegisterRoute;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Salutation\SalutationCollection;

/**
 * The buyer the wallet sheet hands over, as Shopware wants them: addresses in the sales channel's own
 * countries and states, and a customer the order belongs to.
 *
 * A guest gets a guest account from Shopware's own registration (its validation, events and emails),
 * as a guest checkout does, and the shopper is signed in as that guest: Shopware moves the cart and
 * the context to a new token, and the plugin's stored sessions with them. A signed-in customer keeps
 * their account; the wallet's addresses are added to their address book (Shopware orders take their
 * addresses from it), once each.
 *
 * One word for a name is both the first and the last name.
 */
class ExpressBuyer
{
    private const TEXT_MAX = 255;

    private string|false|null $salutation = false;

    /**
     * @param SalesChannelRepository<CountryCollection> $salesChannelCountryRepository
     * @param EntityRepository<CustomerAddressCollection> $customerAddressRepository
     * @param EntityRepository<SalutationCollection> $salutationRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $salesChannelCountryRepository,
        private readonly EntityRepository $customerAddressRepository,
        private readonly EntityRepository $salutationRepository,
        private readonly AbstractRegisterRoute $registerRoute,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly CartSessionStore $store,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Where a partial address from the sheet is (country and state), or null for one the sales
     * channel doesn't ship to.
     *
     * @param array<string, mixed> $address
     * @return array{country: CountryEntity, stateId: ?string}|null
     */
    public function location(array $address, SalesChannelContext $context): ?array
    {
        $country = $this->country(self::text($address['country'] ?? null), $context);
        if ($country === null || !$country->getShippingAvailable()) {
            return null;
        }

        return ['country' => $country, 'stateId' => $this->stateId($country, self::text($address['state'] ?? null))];
    }

    /**
     * The order's addresses and email from the approved sheet.
     *
     * @param array<string, mixed> $payer
     * @return array{email: string, billing: array<string, string>, shipping: array<string, string>|null}
     *
     * @throws ExpressRefused
     */
    public function addresses(array $payer, bool $ships, bool $asksPhone, SalesChannelContext $context): array
    {
        $name = self::text($payer['name'] ?? null);
        $phone = self::text($payer['phone'] ?? null);
        $shipping = null;
        if ($ships) {
            $shipping = $this->address(self::map($payer['shippingAddress'] ?? null), $name, $phone, true, $context);
            if ($shipping === null) {
                throw new ExpressRefused('payCom.express.noShipping', 'We do not ship to this address.');
            }
        }
        $billing = $this->address(self::map($payer['billingAddress'] ?? null), $name, $phone, false, $context) ?? $shipping;
        if ($billing === null) {
            throw new ExpressRefused('payCom.express.checkDetails', 'Please check your billing address.');
        }
        if ($asksPhone && ($billing['phoneNumber'] ?? '') === '') {
            throw new ExpressRefused('payCom.express.checkDetails', 'We need your phone number for the order.');
        }
        $email = strtolower(self::text($payer['email'] ?? null));
        if ($context->getCustomer() === null && filter_var($email, \FILTER_VALIDATE_EMAIL) === false) {
            throw new ExpressRefused('payCom.express.email', 'We need your email address for the order.');
        }

        return ['email' => $email, 'billing' => $billing, 'shipping' => $shipping];
    }

    /**
     * The customer the order belongs to, with the order's addresses.
     *
     * @param array{email: string, billing: array<string, string>, shipping: array<string, string>|null} $addresses
     * @return array{context: SalesChannelContext, billingAddressId: string, shippingAddressId: string, rotated: bool}
     *
     * @throws ExpressRefused
     */
    public function customer(SalesChannelContext $context, array $addresses): array
    {
        $customer = $context->getCustomer();
        if ($customer !== null) {
            $billingId = $this->addressFor($customer, $addresses['billing'], $context);
            $shippingId = $addresses['shipping'] !== null ? $this->addressFor($customer, $addresses['shipping'], $context) : $billingId;

            return ['context' => $context, 'billingAddressId' => $billingId, 'shippingAddressId' => $shippingId, 'rotated' => false];
        }

        $billing = $addresses['billing'];
        $data = [
            'guest' => true,
            'email' => $addresses['email'],
            'firstName' => $billing['firstName'],
            'lastName' => $billing['lastName'],
            'billingAddress' => new RequestDataBag($billing),
        ];
        $salutation = $this->salutationId($context);
        if ($salutation !== null) {
            $data['salutationId'] = $salutation;
            $data['billingAddress']->set('salutationId', $salutation);
        }
        if ($addresses['shipping'] !== null && !self::same($addresses['shipping'], $billing)) {
            $data['shippingAddress'] = new RequestDataBag($addresses['shipping'] + ($salutation !== null ? ['salutationId' => $salutation] : []));
        }

        // Shopware's registration moves the context to a new token, and the context object with it.
        $previousToken = $context->getToken();

        try {
            $response = $this->registerRoute->register(new RequestDataBag($data), $context, false);
        } catch (ConstraintViolationException $e) {
            $fields = [];
            foreach ($e->getViolations() as $violation) {
                $fields[] = $violation->getPropertyPath();
            }
            $this->logger->info('Express checkout: the guest registration was refused', ['fields' => implode(',', array_unique($fields))]);

            throw new ExpressRefused('payCom.express.checkDetails', 'Please check your details at the checkout.');
        }
        $token = (string) $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN, '');
        $guest = $response->getCustomer();
        if ($token === '') {
            // Double opt-in: the guest must confirm their email first (ExpressAvailability keeps the buttons away).
            throw new ExpressRefused('payCom.express.checkDetails', 'Please complete your order at the checkout.');
        }
        $this->store->move($previousToken, $token);
        $signedIn = $this->contextService->get(new SalesChannelContextServiceParameters(
            $context->getSalesChannelId(),
            $token,
            $context->getLanguageId(),
            $context->getCurrencyId(),
            $context->getDomainId(),
            null,
            $guest->getId(),
        ));

        return [
            'context' => $signedIn,
            'billingAddressId' => (string) $guest->getDefaultBillingAddressId(),
            'shippingAddressId' => (string) $guest->getDefaultShippingAddressId(),
            'rotated' => true,
        ];
    }

    /**
     * One of the customer's addresses equal to this one, or a new one in their address book.
     *
     * @param array<string, string> $address
     */
    private function addressFor(CustomerEntity $customer, array $address, SalesChannelContext $context): string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('customerId', $customer->getId()));
        $addressBook = $this->customerAddressRepository->search($criteria, $context->getContext())->getEntities();
        foreach ($addressBook as $existing) {
            $known = array_filter([
                'firstName' => $existing->getFirstName(),
                'lastName' => $existing->getLastName(),
                'street' => $existing->getStreet(),
                'additionalAddressLine1' => (string) $existing->getAdditionalAddressLine1(),
                'zipcode' => (string) $existing->getZipcode(),
                'city' => $existing->getCity(),
                'countryId' => $existing->getCountryId(),
                'countryStateId' => (string) $existing->getCountryStateId(),
                'phoneNumber' => (string) $existing->getPhoneNumber(),
            ], static fn (string $value): bool => $value !== '');
            if (self::same($known, $address)) {
                return $existing->getId();
            }
        }
        $id = Uuid::randomHex();
        $salutation = $this->salutationId($context);
        $this->customerAddressRepository->create([
            ['id' => $id, 'customerId' => $customer->getId()] + $address + ($salutation !== null ? ['salutationId' => $salutation] : []),
        ], $context->getContext());

        return $id;
    }

    /**
     * @param array<string, mixed> $address
     * @return array<string, string>|null
     */
    private function address(array $address, string $payerName, string $phone, bool $forShipping, SalesChannelContext $context): ?array
    {
        $street = self::text($address['line1'] ?? null);
        $city = self::text($address['city'] ?? null);
        $country = $this->country(self::text($address['country'] ?? null), $context);
        if ($street === '' || $city === '' || $country === null || ($forShipping && !$country->getShippingAvailable())) {
            return null;
        }
        [$first, $last] = self::names(self::text($address['name'] ?? null) ?: $payerName);
        $zipcode = self::text($address['postalCode'] ?? null);
        $stateId = $this->stateId($country, self::text($address['state'] ?? null));
        if ($first === '' || ($zipcode === '' && $country->getPostalCodeRequired()) || ($stateId === null && $country->getForceStateInRegistration())) {
            return null;
        }

        return array_filter([
            'firstName' => $first,
            'lastName' => $last,
            'street' => $street,
            'additionalAddressLine1' => self::text($address['line2'] ?? null),
            'zipcode' => $zipcode,
            'city' => $city,
            'countryId' => $country->getId(),
            'countryStateId' => (string) $stateId,
            'phoneNumber' => $phone,
        ], static fn (string $value): bool => $value !== '');
    }

    private function country(string $iso, SalesChannelContext $context): ?CountryEntity
    {
        if (!preg_match('/^[A-Za-z]{2}$/', $iso)) {
            return null;
        }
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('iso', strtoupper($iso)))
            ->addFilter(new EqualsFilter('active', true))
            ->addAssociation('states');

        return $this->salesChannelCountryRepository->search($criteria, $context)->getEntities()->first();
    }

    /** The state by its code (CA, or US-CA) or its name, as wallets give either. */
    private function stateId(CountryEntity $country, string $state): ?string
    {
        if ($state === '') {
            return null;
        }
        $code = strtoupper($state);
        $iso = strtoupper((string) $country->getIso());
        foreach ($country->getStates() ?? [] as $candidate) {
            $short = strtoupper($candidate->getShortCode());
            if ($short === $code || $short === $iso . '-' . $code || mb_strtolower((string) $candidate->getTranslation('name')) === mb_strtolower($state)) {
                return $candidate->getId();
            }
        }

        return null;
    }

    /** Shopware's "not specified" salutation: wallets have none. */
    private function salutationId(SalesChannelContext $context): ?string
    {
        if ($this->salutation === false) {
            $criteria = (new Criteria())->addFilter(new EqualsFilter('salutationKey', 'not_specified'));
            $this->salutation = $this->salutationRepository->searchIds($criteria, $context->getContext())->firstId();
        }

        return $this->salutation;
    }

    /**
     * First and last name: the last word is the last name; one word is both.
     *
     * @return array{string, string}
     */
    public static function names(string $name): array
    {
        $words = preg_split('/\s+/u', trim($name), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return ['', ''];
        }
        if (\count($words) === 1) {
            return [$words[0], $words[0]];
        }
        $last = (string) array_pop($words);

        return [implode(' ', $words), $last];
    }

    /**
     * @param array<string, string> $a
     * @param array<string, string> $b
     */
    private static function same(array $a, array $b): bool
    {
        $normal = static function (array $address): array {
            unset($address['salutationId']);
            $address = array_map(static fn (string $value): string => mb_strtolower(trim($value)), $address);
            ksort($address);

            return $address;
        };

        return $normal($a) === $normal($b);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /** Plain text from the sheet: no control characters, single spaces, at most 255 characters. */
    private static function text(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, self::TEXT_MAX);
    }
}

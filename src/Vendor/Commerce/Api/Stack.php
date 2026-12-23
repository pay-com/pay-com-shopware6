<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Which Pay.com hosts a shop talks to: the sign-in service of "Connect with Pay.com", and each
 * environment's API and JS SDK. Live payments go to api.pay.com, sandbox payments to
 * api.sandbox.pay.com.
 *
 * A key is only ever sent to the API of its stack and environment.
 */
final class Stack
{
    public const PRODUCTION = 'production';
    private const STACKS = [
        self::PRODUCTION => [
            'issuer' => 'https://login.pay.com',
            // Merchants enter API keys.
            'connect' => \false,
            'apis' => [Environment::LIVE => ['https://api.pay.com/v1', 'https://js.pay.com/v1'], Environment::SANDBOX => ['https://api.sandbox.pay.com/v1', 'https://js.staging.pay.com/v1']],
        ],
    ];
    /** @var string */
    private $name;
    private function __construct(string $name)
    {
        $this->name = $name;
    }
    public static function production(): self
    {
        return new self(self::PRODUCTION);
    }
    public static function named(string $name): self
    {
        if (!isset(self::STACKS[$name])) {
            throw new \InvalidArgumentException(sprintf('Unknown Pay.com stack "%s".', $name));
        }
        return new self($name);
    }
    public function name(): string
    {
        return $this->name;
    }
    /** The sign-in service of "Connect with Pay.com". */
    public function issuer(): string
    {
        return self::STACKS[$this->name]['issuer'];
    }
    /** Whether shops can connect there. If not, merchants enter API keys. */
    public function connectAvailable(): bool
    {
        return self::STACKS[$this->name]['connect'];
    }
    public function apiBaseUrl(string $environment): string
    {
        return $this->api($environment)[0];
    }
    /**
     * The Pay.com JS SDK that pays sessions made on that API. Always
     * loaded from Pay.com, never bundled, so SDK fixes reach shops as soon as they deploy.
     */
    public function sdkUrl(string $environment): string
    {
        return $this->api($environment)[1];
    }
    /**
     * @return array{0: string, 1: string}
     */
    private function api(string $environment): array
    {
        if (!isset(self::STACKS[$this->name]['apis'][$environment])) {
            throw new \InvalidArgumentException(sprintf('Unknown Pay.com environment "%s".', $environment));
        }
        return self::STACKS[$this->name]['apis'][$environment];
    }
}

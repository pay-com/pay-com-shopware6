<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
/**
 * A started connect, kept by the shop (server side, per admin user) until the browser returns.
 * The verifier never leaves the shop's server.
 */
final class PendingConnect
{
    /** @var string */
    public $state;
    /** @var string */
    public $codeVerifier;
    /** @var string */
    public $redirectUri;
    /** @var string[] the environments asked for */
    public $environments;
    /** @var string the URL to send the merchant's browser to */
    public $authorizeUrl;
    /** @var int seconds the authorize URL stays valid */
    public $expiresIn;
    /**
     * @param string[] $environments
     */
    public function __construct(string $state, string $codeVerifier, string $redirectUri, array $environments, string $authorizeUrl, int $expiresIn)
    {
        $this->state = $state;
        $this->codeVerifier = $codeVerifier;
        $this->redirectUri = $redirectUri;
        $this->environments = $environments;
        $this->authorizeUrl = $authorizeUrl;
        $this->expiresIn = $expiresIn;
    }
    /**
     * What to store until the return. Everything but the authorize URL.
     *
     * @return array{state: string, code_verifier: string, redirect_uri: string, environments: string[]}
     */
    public function toStorage(): array
    {
        return ['state' => $this->state, 'code_verifier' => $this->codeVerifier, 'redirect_uri' => $this->redirectUri, 'environments' => $this->environments];
    }
    /**
     * @param array<string, mixed> $stored
     */
    public static function fromStorage(array $stored): self
    {
        foreach (['state', 'code_verifier', 'redirect_uri'] as $key) {
            if (!isset($stored[$key]) || !\is_string($stored[$key]) || $stored[$key] === '') {
                throw self::unreadable();
            }
        }
        $environments = $stored['environments'] ?? null;
        if (!\is_array($environments) || $environments === [] || array_diff($environments, Environment::ALL) !== []) {
            throw self::unreadable();
        }
        return new self($stored['state'], $stored['code_verifier'], $stored['redirect_uri'], array_values($environments), '', 0);
    }
    private static function unreadable(): ConnectException
    {
        return new ConnectException('pending_invalid', 'The connect attempt could not be read. Please start again.');
    }
}

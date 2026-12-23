<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
/**
 * A shop's connection to a Pay.com merchant. The API key is only present in the response that
 * created it; Pay.com keeps only its hash.
 */
final class Connection
{
    /** @var string pcn_… */
    public $id;
    /** @var string */
    public $merchantId;
    /** @var string */
    public $merchantName;
    /** @var string Environment::LIVE or SANDBOX */
    public $environment;
    /** @var string|null */
    public $apiBaseUrl;
    /** @var string|null */
    public $apiKey;
    /** @var string active or revoked */
    public $status;
    /** @var string[] */
    public $scopes;
    /** @var string|null ISO 8601 */
    public $createdAt;
    /**
     * @param string[] $scopes
     */
    public function __construct(string $id, string $merchantId, string $merchantName, string $environment, ?string $apiBaseUrl, ?string $apiKey, string $status, array $scopes, ?string $createdAt)
    {
        $this->id = $id;
        $this->merchantId = $merchantId;
        $this->merchantName = $merchantName;
        $this->environment = $environment;
        $this->apiBaseUrl = $apiBaseUrl;
        $this->apiKey = $apiKey;
        $this->status = $status;
        $this->scopes = $scopes;
        $this->createdAt = $createdAt;
    }
    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $merchant = isset($data['merchant']) && \is_array($data['merchant']) ? $data['merchant'] : [];
        $id = self::string($data, 'id');
        $merchantId = self::string($merchant, 'id');
        $environment = self::string($data, 'environment');
        if ($id === null || $merchantId === null || $environment === null || !Environment::isValid($environment)) {
            throw new ConnectException('invalid_response', 'Pay.com sent an unexpected answer. Please try again.');
        }
        // Checked against the stack's API before the key is used (ConnectClient::complete()).
        $apiBaseUrl = self::string($data, 'api_base_url');
        $scopes = isset($data['scopes']) && \is_array($data['scopes']) ? array_values(array_filter($data['scopes'], 'is_string')) : [];
        return new self($id, $merchantId, self::string($merchant, 'name') ?? $merchantId, $environment, $apiBaseUrl !== null ? rtrim($apiBaseUrl, '/') : null, self::string($data, 'api_key'), self::string($data, 'status') ?? 'active', $scopes, self::string($data, 'created_at'));
    }
    /** The connection without its key, for storing next to the encrypted key. */
    public function withoutKey(): self
    {
        $copy = clone $this;
        $copy->apiKey = null;
        return $copy;
    }
    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'merchant' => ['id' => $this->merchantId, 'name' => $this->merchantName], 'environment' => $this->environment, 'api_base_url' => $this->apiBaseUrl, 'status' => $this->status, 'scopes' => $this->scopes, 'created_at' => $this->createdAt];
    }
    /**
     * @param array<string, mixed> $data
     */
    private static function string(array $data, string $key): ?string
    {
        return isset($data[$key]) && \is_string($data[$key]) && $data[$key] !== '' ? $data[$key] : null;
    }
}

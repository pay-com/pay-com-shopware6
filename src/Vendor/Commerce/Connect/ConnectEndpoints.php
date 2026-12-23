<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

/**
 * Where "Connect with Pay.com" talks to: Pay.com's sign-in service, Stack::issuer(). A
 * different issuer only for tests.
 */
final class ConnectEndpoints
{
    /** @var string */
    private $issuer;
    public function __construct(string $issuer)
    {
        $issuer = rtrim($issuer, '/');
        $scheme = parse_url($issuer, \PHP_URL_SCHEME);
        $host = (string) parse_url($issuer, \PHP_URL_HOST);
        if ($scheme !== 'https' && !($scheme === 'http' && self::isLocalHost($host))) {
            throw new \InvalidArgumentException('The Pay.com sign-in address must use https.');
        }
        $this->issuer = $issuer;
    }
    public function issuer(): string
    {
        return $this->issuer;
    }
    public function parUrl(): string
    {
        return $this->issuer . '/oauth2/par';
    }
    public function authorizeUrl(): string
    {
        return $this->issuer . '/oauth2/authorize';
    }
    public function tokenUrl(): string
    {
        return $this->issuer . '/oauth2/token';
    }
    public function connectionsUrl(): string
    {
        return $this->issuer . '/v1/plugin-connections';
    }
    /** Plain http is accepted only for a sign-in service on this machine (for testing). */
    public static function isLocalHost(string $host): bool
    {
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]' || substr($host, -10) === '.localhost' || substr($host, -5) === '.test';
    }
}

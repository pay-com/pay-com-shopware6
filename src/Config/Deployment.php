<?php

declare(strict_types=1);

namespace PayCom\Shopware\Config;

use PayCom\Shopware\Vendor\Commerce\Api\Stack;
use PayCom\Shopware\Vendor\Commerce\Connect\ConnectEndpoints;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;

/**
 * What only the server's environment sets (`.env` or the process environment), never the admin:
 *
 * - PAY_COM_CONNECT_ISSUER: another sign-in service, for development and tests.
 * - PAY_COM_SDK_URL: another build of the Pay.com JS SDK, for development and tests.
 * - PAY_COM_SECRET_KEY: key material for the secrets this plugin encrypts; APP_SECRET otherwise.
 * - APP_URL: the shop's own address, for Connect.
 * - PAY_COM_PUBLIC_URL: the address Pay.com reaches the shop at, when it isn't APP_URL (a proxy or
 *   tunnel); APP_URL otherwise. The webhook endpoint and the copy-of-site guard use it.
 */
class Deployment
{
    public function stack(): Stack
    {
        return Stack::production();
    }

    public function connectEndpoints(): ConnectEndpoints
    {
        $issuer = self::env('PAY_COM_CONNECT_ISSUER');

        return new ConnectEndpoints($issuer !== '' ? $issuer : $this->stack()->issuer());
    }

    public function connectAvailable(): bool
    {
        return self::env('PAY_COM_CONNECT_ISSUER') !== '' || $this->stack()->connectAvailable();
    }

    public function sdkUrl(string $environment): string
    {
        $override = self::env('PAY_COM_SDK_URL');

        return $override !== '' ? $override : $this->stack()->sdkUrl($environment) . '/index.js';
    }

    /** Pay.com's JS host of an environment, which serves Apple Pay's domain association file. */
    public function jsHost(string $environment): string
    {
        return rtrim(preg_replace('#/v1/?$#', '', $this->stack()->sdkUrl($environment)) ?? '', '/');
    }

    public function appUrl(): string
    {
        return rtrim(self::env('APP_URL'), '/');
    }

    public function publicUrl(): string
    {
        $public = rtrim(self::env('PAY_COM_PUBLIC_URL'), '/');

        return $public !== '' ? $public : $this->appUrl();
    }

    /** The shop's host and path, for the copy-of-site guard: lower-case host, path without a trailing slash. */
    public function siteKey(): string
    {
        $url = $this->publicUrl();

        return strtolower((string) parse_url($url, \PHP_URL_HOST)) . rtrim((string) parse_url($url, \PHP_URL_PATH), '/');
    }

    public function secretMaterial(): string
    {
        $own = self::env('PAY_COM_SECRET_KEY');

        return $own !== '' ? $own : self::env('APP_SECRET');
    }

    private static function env(string $name): string
    {
        $value = EnvironmentHelper::getVariable($name, '');

        return \is_scalar($value) ? trim((string) $value) : '';
    }
}

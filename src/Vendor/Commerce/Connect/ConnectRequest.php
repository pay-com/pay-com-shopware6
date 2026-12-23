<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Connect;

use PayCom\Shopware\Vendor\Commerce\Api\Environment;
/**
 * What the shop asks for when it starts connecting.
 */
final class ConnectRequest
{
    /** @var string woocommerce, magento, ... */
    public $platform;
    /** @var string the shop's home URL, shown to the merchant on the consent screen */
    public $siteUrl;
    /** @var string where Pay.com sends the browser back; same origin as $siteUrl */
    public $redirectUri;
    /** @var string[] the environments to connect: Environment::LIVE and/or SANDBOX */
    public $environments;
    /** @var string */
    public $pluginVersion;
    /**
     * @param string[] $environments
     */
    public function __construct(string $platform, string $siteUrl, string $redirectUri, array $environments, string $pluginVersion)
    {
        $environments = array_values(array_unique($environments));
        if ($environments === [] || array_diff($environments, Environment::ALL) !== []) {
            throw new \InvalidArgumentException('Connect live, sandbox or both.');
        }
        if (self::origin($redirectUri) !== self::origin($siteUrl)) {
            throw new \InvalidArgumentException('The return address must be on the shop\'s own site.');
        }
        // Pay.com also requires the return path at or under the site's path.
        $sitePath = rtrim((string) parse_url($siteUrl, \PHP_URL_PATH), '/') . '/';
        $redirectPath = (string) parse_url($redirectUri, \PHP_URL_PATH);
        if (strpos(rtrim($redirectPath, '/') . '/', $sitePath) !== 0) {
            throw new \InvalidArgumentException('The return address must be under the shop\'s address.');
        }
        if (parse_url($siteUrl, \PHP_URL_QUERY) !== null || parse_url($siteUrl, \PHP_URL_FRAGMENT) !== null) {
            throw new \InvalidArgumentException('The shop\'s address can\'t have a query or fragment.');
        }
        $this->platform = $platform;
        $this->siteUrl = $siteUrl;
        $this->redirectUri = $redirectUri;
        $this->environments = $environments;
        $this->pluginVersion = $pluginVersion;
    }
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Not an absolute URL: ' . $url);
        }
        $scheme = strtolower($parts['scheme']);
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }
}

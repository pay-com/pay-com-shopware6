<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Sends one HTTP request. Each platform provides its own (wp_remote_request on WordPress,
 * Magento's HTTP client on Magento) so the core adds no HTTP library to the shop.
 */
interface HttpTransport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws TransportException when no HTTP response was received (DNS, TLS, timeout).
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse;
}

<?php

declare(strict_types=1);

namespace PayCom\Shopware\Api;

use PayCom\Shopware\Vendor\Commerce\Api\HttpResponse;
use PayCom\Shopware\Vendor\Commerce\Api\HttpTransport;
use PayCom\Shopware\Vendor\Commerce\Api\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * commerce-core's HttpTransport on Symfony's HTTP client, which Shopware ships. Never logs a header or
 * body: the API key travels in a header, client secrets in bodies.
 */
class Transport implements HttpTransport
{
    private ?HttpClientInterface $client;

    public function __construct(?HttpClientInterface $client = null)
    {
        $this->client = $client;
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        $this->client ??= HttpClient::create();
        $options = ['headers' => $headers, 'timeout' => $timeoutSeconds, 'max_duration' => $timeoutSeconds, 'max_redirects' => 0];
        if ($body !== null) {
            $options['body'] = $body;
        }

        try {
            $response = $this->client->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
            $responseHeaders = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                $responseHeaders[strtolower($name)] = implode(', ', $values);
            }
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Request to Pay.com failed: ' . (string) parse_url($url, \PHP_URL_HOST) . ' could not be reached.', 0, $e);
        }

        return new HttpResponse($status, $content, $responseHeaders);
    }
}

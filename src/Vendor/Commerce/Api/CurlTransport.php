<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Fallback transport for platforms without an HTTP client of their own. Requires ext-curl.
 */
final class CurlTransport implements HttpTransport
{
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
    {
        if ($method === '') {
            throw new \InvalidArgumentException('HTTP method is empty.');
        }
        if (!\function_exists('curl_init') && !\function_exists('PayCom\Shopware\Vendor\curl_init')) {
            throw new TransportException('ext-curl is not installed.');
        }
        $handle = curl_init($url);
        if ($handle === \false) {
            throw new TransportException('Could not initialise cURL.');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $responseHeaders = [];
        curl_setopt_array($handle, [\CURLOPT_CUSTOMREQUEST => $method, \CURLOPT_HTTPHEADER => $headerLines, \CURLOPT_RETURNTRANSFER => \true, \CURLOPT_TIMEOUT => $timeoutSeconds, \CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds), \CURLOPT_SSL_VERIFYPEER => \true, \CURLOPT_SSL_VERIFYHOST => 2, \CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
            $parts = explode(':', $line, 2);
            if (\count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return \strlen($line);
        }]);
        if ($body !== null) {
            curl_setopt($handle, \CURLOPT_POSTFIELDS, $body);
        }
        $responseBody = curl_exec($handle);
        if (!\is_string($responseBody)) {
            $error = curl_error($handle);
            curl_close($handle);
            throw new TransportException('Request to Pay.com failed: ' . $error);
        }
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return new HttpResponse($status, $responseBody, $responseHeaders);
    }
}

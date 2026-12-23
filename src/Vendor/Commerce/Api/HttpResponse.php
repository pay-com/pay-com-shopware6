<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

final class HttpResponse
{
    /** @var int */
    public $status;
    /** @var string */
    public $body;
    /** @var array<string, string> lower-cased header names */
    public $headers;
    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status, string $body, array $headers = [])
    {
        $this->status = $status;
        $this->body = $body;
        $this->headers = array_change_key_case($headers, \CASE_LOWER);
    }
}

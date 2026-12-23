<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Webhook;

/**
 * Verifies the Pay-Signature header: "t=<unix ms>,v1=<hex>[,v1=<hex>…]", where each v1 is
 * HMAC-SHA256("<t>.<raw body>", endpoint secret) in lower-case hex.
 *
 * Pay.com re-sends the original signed request on every retry (every 15 minutes for up to
 * 24 hours) and on manual resends from the dashboard, so a timestamp window would reject
 * legitimate deliveries. The age check is therefore off by default. Replays are harmless
 * anyway: an event only triggers Finalizer::finalize(), which re-reads the API, and
 * platforms de-duplicate event ids.
 */
final class SignatureVerifier
{
    /** @var string[] */
    private $secrets;
    /** @var int|null */
    private $toleranceMs;
    /** @var callable(): int */
    private $nowMs;
    /**
     * @param string[] $secrets the current secret first; during rotation, also the previous one.
     * @param int|null $toleranceMs null disables the age check.
     * @param (callable(): int)|null $nowMs
     */
    public function __construct(array $secrets, ?int $toleranceMs = null, ?callable $nowMs = null)
    {
        $secrets = array_values(array_filter($secrets, static function (string $secret): bool {
            return $secret !== '';
        }));
        if ($secrets === []) {
            throw new \InvalidArgumentException('At least one webhook signing secret is required.');
        }
        $this->secrets = $secrets;
        $this->toleranceMs = $toleranceMs;
        $this->nowMs = $nowMs ?? static function (): int {
            return (int) floor(microtime(\true) * 1000);
        };
    }
    /**
     * @throws InvalidSignature
     */
    public function verify(string $header, string $rawBody): void
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $element) {
            $pair = explode('=', trim($element), 2);
            if (\count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't') {
                $timestamp = $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = strtolower($pair[1]);
            }
        }
        if ($timestamp === null || $timestamp === '' || !ctype_digit($timestamp)) {
            throw new InvalidSignature('Pay-Signature has no valid timestamp.');
        }
        if ($signatures === []) {
            throw new InvalidSignature('Pay-Signature has no v1 signature.');
        }
        if ($this->toleranceMs !== null) {
            $age = ($this->nowMs)() - (int) $timestamp;
            if ($age > $this->toleranceMs) {
                throw new InvalidSignature('Pay-Signature timestamp is too old.');
            }
        }
        foreach ($this->secrets as $secret) {
            $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return;
                }
            }
        }
        throw new InvalidSignature('Pay-Signature does not match the request body.');
    }
}

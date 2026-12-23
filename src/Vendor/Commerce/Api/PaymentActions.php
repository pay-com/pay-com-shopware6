<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Api;

/**
 * Captures, cancellations and refunds that can be tried again.
 *
 * Pay.com keeps the first answer to an idempotency key for 24 hours, an error too, and gives it again
 * to every later request with that key. So after an error answer the same key can never succeed, while
 * a new key after a lost answer could move the money twice. Each action here:
 *
 * 0. for a refund or capture, looks whether an earlier call made it;
 * 1. sends the caller's key. A lost answer (TransportException) or a "try later" one (409, 429, 502 to
 *    504) is thrown: the caller tries again later with the same key;
 * 2. after any other error, reads at Pay.com whether the action was done after all, and then returns it;
 * 3. after a refusal, sends it once more with a key of its own for this hour. That error is thrown;
 * 4. after a server error, throws UnknownOutcomeException instead: the provider may have received the
 *    request, and Pay.com doesn't list a refund or capture that ended this way. Calling again later can
 *    move the money twice: only a person who checked the dashboard may, never a schedule.
 */
final class PaymentActions
{
    /** Marks the refunds of one action in their metadata, to find one whose answer was an error. */
    public const REFUND_KEY = 'refund_key';
    /** @var Client */
    private $client;
    /** @var callable(): int */
    private $clock;
    /**
     * @param (callable(): int)|null $clock Unix time, for tests
     */
    public function __construct(Client $client, ?callable $clock = null)
    {
        $this->client = $client;
        $this->clock = $clock ?? 'time';
    }
    /**
     * @param int|null $amount minor units; null refunds the full charge.
     * @param string   $key    one per refund: a second refund of the same amount needs another.
     * @param array<string, string> $metadata
     * @return array<string, mixed> the refund. See isPending(): the money may not have moved yet.
     * @throws ApiException|TransportException
     */
    public function refund(string $chargeId, ?int $amount, ?string $reference, string $key, array $metadata = []): array
    {
        // Looks first: after a day Pay.com has forgotten the key, and would refund again.
        $earlier = $this->refundsWith($chargeId, $key);
        $failed = 0;
        foreach ($earlier as $refund) {
            if (!self::isFailed($refund)) {
                return $refund;
            }
            ++$failed;
        }
        $metadata[self::REFUND_KEY] = $key;
        return $this->run(
            // The key's own answer still says "pending" for a refund that failed later.
            $failed > 0 ? $key . '-after-' . $failed : $key,
            function (string $key) use ($chargeId, $amount, $reference, $metadata): array {
                return self::accepted($this->client->createRefund($chargeId, $amount, $reference, $key, $metadata));
            },
            function () use ($chargeId, $key): ?array {
                return $this->findRefund($chargeId, $key);
            }
        );
    }
    /**
     * Captures a hold once: called again for the same amount, it returns that capture.
     *
     * @param int|null $amount minor units; null captures the full hold.
     * @return array<string, mixed> the capture's charge
     * @throws ApiException|TransportException
     */
    public function capture(string $holdId, ?int $amount, string $key): array
    {
        $earlier = self::captureOf($this->client->getHold($holdId), $amount);
        if ($earlier !== null) {
            return $earlier;
        }
        return $this->run($key, function (string $key) use ($holdId, $amount): array {
            return self::accepted($this->client->captureHold($holdId, $amount, $key));
        }, function () use ($holdId, $amount): ?array {
            return self::captureOf($this->client->getHold($holdId), $amount);
        });
    }
    /**
     * @return array<string, mixed> the hold, cancelled
     * @throws ApiException|TransportException also when Pay.com answers with a hold that still stands:
     *                                         the provider refused to release it
     */
    public function cancel(string $holdId, string $key): array
    {
        return $this->run($key, function (string $key) use ($holdId): array {
            $hold = $this->client->cancelHold($holdId, $key);
            if (!self::isCancelled($hold)) {
                throw new ApiException(400, null, null, 'The authorization could not be cancelled.');
            }
            return $hold;
        }, function () use ($holdId): ?array {
            $hold = $this->client->getHold($holdId);
            return self::isCancelled($hold) ? $hold : null;
        }, \true);
    }
    /**
     * The refund an earlier refund() with this key made, or null. After a lost answer, a caller that
     * won't send the refund again uses it to learn what became of it.
     *
     * @return array<string, mixed>|null
     */
    public function findRefund(string $chargeId, string $key): ?array
    {
        foreach ($this->refundsWith($chargeId, $key) as $refund) {
            if (!self::isFailed($refund)) {
                return $refund;
            }
        }
        return null;
    }
    /**
     * The refunds refund() made with this key, those that failed too. Pay.com leaves out one that ended
     * in an error at the provider.
     *
     * @return array<int, array<string, mixed>>
     */
    private function refundsWith(string $chargeId, string $key): array
    {
        $refunds = $this->client->getCharge($chargeId)['refunds'] ?? null;
        $items = \is_array($refunds) && isset($refunds['data']) && \is_array($refunds['data']) ? $refunds['data'] : [];
        return array_values(array_filter($items, static function ($refund) use ($key): bool {
            return \is_array($refund) && self::metadata($refund, self::REFUND_KEY) === $key;
        }));
    }
    /**
     * Whether Pay.com accepted a refund that hasn't gone through yet: it can still fail
     * (refund.failed).
     *
     * @param array<string, mixed> $refund
     */
    public static function isPending(array $refund): bool
    {
        return ($refund['status'] ?? null) === 'pending';
    }
    /**
     * @param array<string, mixed> $refund
     */
    public static function isFailed(array $refund): bool
    {
        return \in_array($refund['status'] ?? null, ['failed', 'blocked'], \true);
    }
    /**
     * @param callable(string): array<string, mixed>  $send
     * @param callable(): (array<string, mixed>|null) $done
     * @param bool                                    $harmless whether doing it twice moves no money twice
     * @return array<string, mixed>
     */
    private function run(string $key, callable $send, callable $done, bool $harmless = \false): array
    {
        try {
            return $send($key);
        } catch (ApiException $e) {
            if ($e->isSameKeyRetryable()) {
                throw $e;
            }
            $result = $done();
            if ($result !== null) {
                return $result;
            }
            if (!$harmless && self::mayBeDone($e)) {
                throw UnknownOutcomeException::after($e);
            }
        }
        try {
            return $send($key . '-' . gmdate('YmdH', ($this->clock)()));
        } catch (ApiException $e) {
            if ($harmless || !self::mayBeDone($e)) {
                throw $e;
            }
            $result = $done();
            if ($result !== null) {
                return $result;
            }
            throw UnknownOutcomeException::after($e);
        }
    }
    /** An error that doesn't rule out that the provider did it. */
    private static function mayBeDone(ApiException $e): bool
    {
        return $e->isIdempotencyMismatch() || $e->httpStatus() >= 500 && !$e->isSameKeyRetryable();
    }
    /**
     * A refund or capture that Pay.com answers as created can still say that it failed.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function accepted(array $result): array
    {
        if (self::isFailed($result)) {
            $message = $result['failure_message'] ?? null;
            throw new ApiException(400, null, null, \is_string($message) && $message !== '' ? $message : 'It was refused.');
        }
        return $result;
    }
    /** @param array<string, mixed> $hold */
    private static function isCancelled(array $hold): bool
    {
        return !empty($hold['canceled']) || ($hold['status'] ?? null) === 'canceled';
    }
    /**
     * The hold's capture, when it was captured for this amount.
     *
     * @param array<string, mixed> $hold
     * @return array<string, mixed>|null
     */
    private static function captureOf(array $hold, ?int $amount): ?array
    {
        if (($hold['status'] ?? null) !== 'succeeded') {
            return null;
        }
        $wanted = $amount ?? (isset($hold['amount']) ? (int) $hold['amount'] : null);
        $charges = isset($hold['charges']['data']) && \is_array($hold['charges']['data']) ? $hold['charges']['data'] : [];
        foreach ($charges as $charge) {
            if (\is_array($charge) && \in_array($charge['status'] ?? 'succeeded', ['succeeded', 'pending'], \true) && ($wanted === null || !isset($charge['amount']) || (int) $charge['amount'] === $wanted)) {
                return $charge;
            }
        }
        return null;
    }
    /**
     * A resource inside another carries its metadata as {"fields": {"key": {"stringValue": …}}}.
     *
     * @param array<string, mixed> $resource
     */
    private static function metadata(array $resource, string $key): ?string
    {
        $metadata = isset($resource['metadata']) && \is_array($resource['metadata']) ? $resource['metadata'] : [];
        $value = $metadata[$key] ?? $metadata['fields'][$key]['stringValue'] ?? $metadata['fields'][$key]['string_value'] ?? null;
        return \is_scalar($value) ? (string) $value : null;
    }
}

<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * Wraps a platform's Logger so nothing sensitive reaches its log: saved payment method and
 * token ids are shortened (Redact::text()), and context entries whose key names a secret or
 * card data are dropped, at any depth. Platforms wrap their own logger in it once.
 */
final class RedactingLogger implements Logger
{
    /**
     * Context keys (lower case, compared after removing "-" and "_") that are never logged, and
     * any key ending in "apikey", which covers every header an API key travels in.
     */
    private const SECRET_KEYS = ['secret', 'clientsecret', 'webhooksecret', 'password', 'token', 'accesstoken', 'authorization', 'codeverifier', 'code', 'card', 'cardnumber', 'number', 'pan', 'cvv', 'cvc', 'expmonth', 'expyear', 'encryptedcard'];
    /** @var Logger */
    private $inner;
    public function __construct(Logger $inner)
    {
        $this->inner = $inner;
    }
    public function info(string $message, array $context = []): void
    {
        $this->inner->info(Redact::text($message), self::context($context));
    }
    public function warning(string $message, array $context = []): void
    {
        $this->inner->warning(Redact::text($message), self::context($context));
    }
    public function error(string $message, array $context = []): void
    {
        $this->inner->error(Redact::text($message), self::context($context));
    }
    /**
     * @param array<mixed> $context
     * @return array<string, mixed>
     */
    public static function context(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $name = strtolower(str_replace(['-', '_'], '', (string) $key));
            if (substr($name, -6) === 'apikey' || \in_array($name, self::SECRET_KEYS, \true)) {
                $clean[(string) $key] = '[redacted]';
                continue;
            }
            if (\is_array($value)) {
                $clean[(string) $key] = self::context($value);
            } elseif (\is_string($value)) {
                $clean[(string) $key] = Redact::text($value);
            } elseif ($value instanceof \Throwable) {
                $clean[(string) $key] = \get_class($value) . ': ' . Redact::text($value->getMessage());
            } elseif (\is_scalar($value) || $value === null) {
                $clean[(string) $key] = $value;
            } else {
                $clean[(string) $key] = \is_object($value) ? \get_class($value) : \gettype($value);
            }
        }
        return $clean;
    }
}

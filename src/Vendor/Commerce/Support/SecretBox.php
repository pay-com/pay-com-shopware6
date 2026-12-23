<?php

declare (strict_types=1);
namespace PayCom\Shopware\Vendor\Commerce\Support;

/**
 * Encrypts secrets (API keys, webhook secrets) before a platform stores them in its database.
 *
 * It protects against leaks of the database alone: SQL dumps, backups, staging copies, read-only
 * SQL injection. It does not protect against someone who can also read the shop's config, where
 * the key material lives.
 *
 * XSalsa20-Poly1305 (sodium secretbox). WordPress ships sodium_compat, so this works on PHP 7.4
 * without ext-sodium.
 */
final class SecretBox
{
    private const PREFIX = 'pcsb1:';
    /** @var string 32 bytes */
    private $key;
    public function __construct(string $key)
    {
        if (\strlen($key) !== 32) {
            throw new \InvalidArgumentException('The encryption key must be 32 bytes.');
        }
        $this->key = $key;
    }
    /**
     * A 32-byte key from the platform's own secret material (for example WordPress's
     * LOGGED_IN_KEY and LOGGED_IN_SALT), separated by purpose.
     */
    public static function fromMaterial(string $material, string $purpose): self
    {
        if (\strlen($material) < 32) {
            throw new \InvalidArgumentException('Not enough key material to encrypt secrets.');
        }
        return new self(hash_hkdf('sha256', $material, 32, 'pay-com-secretbox:' . $purpose));
    }
    public static function isAvailable(): bool
    {
        return \function_exists('sodium_crypto_secretbox') && \function_exists('sodium_crypto_secretbox_open');
    }
    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(24);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->key));
    }
    /**
     * @throws SecretBoxException when the value was not made with this key (key material changed) or was altered.
     */
    public function decrypt(string $stored): string
    {
        if (strpos($stored, self::PREFIX) !== 0) {
            throw new SecretBoxException('The value is not encrypted.');
        }
        $raw = base64_decode(substr($stored, \strlen(self::PREFIX)), \true);
        if ($raw === \false || \strlen($raw) < 24 + 16) {
            throw new SecretBoxException('The encrypted value is damaged.');
        }
        $plaintext = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $this->key);
        if ($plaintext === \false) {
            throw new SecretBoxException('The encrypted value could not be opened with this site\'s key.');
        }
        return $plaintext;
    }
    public static function isEncrypted(string $stored): bool
    {
        return strpos($stored, self::PREFIX) === 0;
    }
}

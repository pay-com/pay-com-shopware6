<?php

declare(strict_types=1);

namespace PayCom\Shopware\Config;

use PayCom\Shopware\Vendor\Commerce\Support\SecretBox;
use PayCom\Shopware\Vendor\Commerce\Support\SecretBoxException;

/**
 * Encrypts what this plugin keeps that must never be readable from the database or a config export:
 * API keys, webhook signing secrets, client secrets and return tokens. Shopware's system config is
 * plain JSON, so the values are sealed with commerce-core's SecretBox (libsodium), with a key derived from
 * PAY_COM_SECRET_KEY, or APP_SECRET when that isn't set.
 */
class SecretStore
{
    private ?SecretBox $box = null;

    public function __construct(private readonly Deployment $deployment)
    {
    }

    public function seal(string $plaintext): string
    {
        return $this->box()->encrypt($plaintext);
    }

    /** The plaintext, or '' when the value was sealed with other key material (a copied database) or altered. */
    public function open(string $stored): string
    {
        if ($stored === '') {
            return '';
        }

        try {
            return $this->box()->decrypt($stored);
        } catch (SecretBoxException) {
            return '';
        }
    }

    private function box(): SecretBox
    {
        return $this->box ??= SecretBox::fromMaterial($this->deployment->secretMaterial(), 'pay-com-shopware6');
    }
}

<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

/**
 * Checks a DNS provider's name, which sites refer to it by, and which names its credentials file.
 */
trait DnsProviderNameTrait
{
    /**
     * @throws InvalidConfigException - if the name isn't just letters, digits, dashes and underscores.
     */
    protected static function assertValidName(string $name): void
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $name) !== 1)
        {
            $rule = "can only have letters, digits, dashes and underscores";
            throw new InvalidConfigException("The DNS provider name \"{$name}\" {$rule}.");
        }
    }


    /**
     * @throws InvalidConfigException - if the credential is empty, or has a line break in it, which could add other
     * settings to certbot's credentials file.
     */
    protected static function assertValidCredential(string $name, string $credential, string $what): void
    {
        if (trim($credential) === "" || preg_match('/[\r\n]/', $credential) === 1)
        {
            throw new InvalidConfigException("The DNS provider \"{$name}\"'s {$what} is empty, or has a line break.");
        }
    }
}

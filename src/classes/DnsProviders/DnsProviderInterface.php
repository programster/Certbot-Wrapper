<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;

/**
 * A DNS provider from the config's dnsProviders section, with the credentials certbot's plugin for it needs to add
 * the TXT records that prove each domain is yours.
 */
interface DnsProviderInterface
{
    /**
     * Write the credentials file certbot's plugin for this provider reads, if it reads one, into $directory, readable
     * only by its owner. Does nothing for a provider whose plugin reads its credentials from the environment.
     */
    public function writeCredentialsFile(string $directory): void;

    /**
     * Get certbot's arguments for this provider's plugin, given the directory writeCredentialsFile() wrote to.
     * @return list<string>
     */
    public function getCertbotArguments(string $credentialsDirectory): array;

    /**
     * Get the environment variables certbot's plugin reads this provider's credentials from, if it reads any.
     * @return array<string, string>
     */
    public function getCertbotEnvironment(): array;

    /**
     * Get the name the config's sites use to refer to this provider.
     */
    public function getName(): string;

    /**
     * Get what kind of provider it is.
     */
    public function getType(): DnsProviderTypeEnum;
}

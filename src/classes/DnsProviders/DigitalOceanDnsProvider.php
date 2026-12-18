<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;

/**
 * DigitalOcean, with an API token that can write to its domains.
 */
final readonly class DigitalOceanDnsProvider extends AbstractTokenDnsProvider
{
    protected function getCredentialsFileContent(): string
    {
        return "dns_digitalocean_token = {$this->m_token}" . PHP_EOL;
    }


    # Accessors
    public function getType(): DnsProviderTypeEnum { return DnsProviderTypeEnum::DIGITAL_OCEAN; }
}

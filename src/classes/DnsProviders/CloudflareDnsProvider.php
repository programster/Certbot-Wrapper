<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;

/**
 * Cloudflare, with an API token that can edit the zones' DNS records.
 */
final readonly class CloudflareDnsProvider extends AbstractTokenDnsProvider
{
    protected function getCredentialsFileContent(): string
    {
        return "dns_cloudflare_api_token = {$this->m_token}" . PHP_EOL;
    }


    # Accessors
    public function getType(): DnsProviderTypeEnum { return DnsProviderTypeEnum::CLOUDFLARE; }
}

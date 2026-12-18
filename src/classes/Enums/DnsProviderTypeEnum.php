<?php

namespace Programster\CertbotWrapper\Enums;

/**
 * The kinds of DNS provider certbot can add the TXT records to. Each value is also the name of certbot's plugin for it.
 */
enum DnsProviderTypeEnum: string
{
    case CLOUDFLARE = "cloudflare";
    case DIGITAL_OCEAN = "digitalocean";
    case AWS_ROUTE53 = "route53";
}

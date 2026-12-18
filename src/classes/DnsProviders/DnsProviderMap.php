<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\Collections\AbstractReadonlyMap;

/**
 * The config's DNS providers, by name, for its sites to look up.
 * @extends AbstractReadonlyMap<DnsProviderInterface, DnsProviderEntry>
 */
final readonly class DnsProviderMap extends AbstractReadonlyMap
{
    public function __construct(DnsProviderEntry ...$entries)
    {
        parent::__construct(...$entries);
    }
}

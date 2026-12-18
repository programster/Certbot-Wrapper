<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\Collections\AbstractEntry;

/**
 * A DNS provider, keyed by its name, in a DnsProviderMap.
 * @extends AbstractEntry<DnsProviderInterface>
 */
final readonly class DnsProviderEntry extends AbstractEntry
{
    public function __construct(string $key, DnsProviderInterface $provider)
    {
        parent::__construct($key, $provider);
    }


    /**
     * Create the entry for a provider, keyed by its own name, so the two can't differ.
     */
    public static function createUsingProvider(DnsProviderInterface $provider): DnsProviderEntry
    {
        return new DnsProviderEntry($provider->getName(), $provider);
    }
}

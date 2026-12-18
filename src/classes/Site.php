<?php

namespace Programster\CertbotWrapper;

use Programster\CertbotWrapper\DnsProviders\DnsProviderInterface;
use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

/**
 * A certificate to fetch: the domains it's for, the DNS provider that proves they're yours, and the folder, within
 * the output folder, its files are copied to.
 */
final readonly class Site
{
    private string $m_destFolder;
    private string $m_certName;
    private DnsProviderInterface $m_dnsProvider;

    /** @var list<string> */
    private array $m_domains;


    /**
     * @param string $destFolder - the folder its files are copied to, relative to the output folder, e.g. "example" or
     * "some/long/path/example". Each part of it can only have letters, digits, dots, dashes and underscores, and
     * must start with a letter or digit, so it can never lead outside the output folder.
     *
     * @param DnsProviderInterface $dnsProvider - the DNS provider that adds the TXT records for its domains.
     *
     * @param string ...$domains - the domains the certificate is for, e.g. "example.com" or "*.example.com".
     *
     * @throws InvalidConfigException - if the folder or any domain isn't valid, or there are no domains, or one is
     * listed twice.
     */
    public function __construct(string $destFolder, DnsProviderInterface $dnsProvider, string ...$domains)
    {
        $folder = trim($destFolder, "/");
        $partPattern = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';

        foreach (explode("/", $folder) as $part)
        {
            if (preg_match($partPattern, $part) !== 1)
            {
                $rule = "can only have letters, digits, dots, dashes and underscores, with each part between slashes"
                    . " starting with a letter or digit";

                throw new InvalidConfigException("The destFolder \"{$destFolder}\" {$rule}.");
            }
        }

        if (count($domains) === 0)
        {
            throw new InvalidConfigException("The site \"{$folder}\" needs a list of the domains it's for.");
        }

        $normalisedDomains = [];

        foreach ($domains as $domain)
        {
            $normalised = strtolower(trim($domain));
            $domainPattern = '/^(\*\.)?([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';

            if (preg_match($domainPattern, $normalised) !== 1)
            {
                throw new InvalidConfigException("The site \"{$folder}\" has \"{$domain}\", which isn't a domain.");
            }

            if (in_array($normalised, $normalisedDomains, true) === true)
            {
                throw new InvalidConfigException("The site \"{$folder}\" lists \"{$normalised}\" twice.");
            }

            $normalisedDomains[] = $normalised;
        }

        $this->m_destFolder = $folder;

        # Certbot's name for the certificate (its "lineage"), made from the folder, e.g. "some_long_path_example", so
        # it's always copied from the right place, rather than certbot naming it after its first domain.
        $this->m_certName = str_replace("/", "_", $folder);
        $this->m_dnsProvider = $dnsProvider;
        $this->m_domains = $normalisedDomains;
    }


    /**
     * Get its domains as a set, in a form that's the same for any two sites with the same domains, whatever order
     * they're listed in, e.g. to find sites that would get the same certificate.
     */
    public function getDomainSetKey(): string
    {
        $domains = $this->m_domains;
        sort($domains);
        return implode(",", $domains);
    }


    # Accessors
    public function getDestFolder(): string { return $this->m_destFolder; }
    public function getCertName(): string { return $this->m_certName; }
    public function getDnsProvider(): DnsProviderInterface { return $this->m_dnsProvider; }

    /** @return list<string> */
    public function getDomains(): array { return $this->m_domains; }
}

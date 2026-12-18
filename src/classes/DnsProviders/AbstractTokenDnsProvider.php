<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

/**
 * A DNS provider whose certbot plugin takes an API token, in a credentials file, and waits a set time for the TXT
 * records to reach every DNS server.
 */
abstract readonly class AbstractTokenDnsProvider implements DnsProviderInterface
{
    use DnsProviderNameTrait;

    public const int DEFAULT_PROPAGATION_SECONDS = 30;
    public const int MAX_PROPAGATION_SECONDS = 3600;

    protected string $m_name;
    protected string $m_token;
    protected int $m_propagationSeconds;


    /**
     * @param string $name - the name the config's sites use to refer to it.
     *
     * @param string $token - the provider's API token.
     *
     * @param int $propagationSeconds - how long to wait, after adding the TXT records, for them to reach every DNS
     * server, before Let's Encrypt checks them.
     *
     * @throws InvalidConfigException - if any of them isn't valid.
     */
    public function __construct(
        string $name,
        string $token,
        int $propagationSeconds = self::DEFAULT_PROPAGATION_SECONDS
    )
    {
        self::assertValidName($name);
        self::assertValidCredential($name, $token, "API token");

        if ($propagationSeconds < 1 || $propagationSeconds > self::MAX_PROPAGATION_SECONDS)
        {
            $range = "from 1 to " . self::MAX_PROPAGATION_SECONDS;
            throw new InvalidConfigException("The DNS provider \"{$name}\"'s propagationTime must be {$range}.");
        }

        $this->m_name = $name;
        $this->m_token = $token;
        $this->m_propagationSeconds = $propagationSeconds;
    }


    public function writeCredentialsFile(string $directory): void
    {
        $path = $this->getCredentialsFilePath($directory);
        $previousUmask = umask(0077);
        $written = file_put_contents($path, $this->getCredentialsFileContent());
        umask($previousUmask);

        if ($written === false || chmod($path, 0600) === false)
        {
            throw new \RuntimeException("Couldn't write the credentials file for DNS provider \"{$this->m_name}\".");
        }
    }


    public function getCertbotArguments(string $credentialsDirectory): array
    {
        $plugin = $this->getType()->value;

        return [
            "--dns-{$plugin}",
            "--dns-{$plugin}-credentials",
            $this->getCredentialsFilePath($credentialsDirectory),
            "--dns-{$plugin}-propagation-seconds",
            (string)$this->m_propagationSeconds,
        ];
    }


    public function getCertbotEnvironment(): array
    {
        return [];
    }


    /**
     * Get the contents of certbot's credentials file for this provider, which holds its API token.
     */
    abstract protected function getCredentialsFileContent(): string;


    private function getCredentialsFilePath(string $directory): string
    {
        return "{$directory}/{$this->m_name}.ini";
    }


    # Accessors
    public function getName(): string { return $this->m_name; }
    public function getPropagationSeconds(): int { return $this->m_propagationSeconds; }
}

<?php

namespace Programster\CertbotWrapper\DnsProviders;

use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;
use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

/**
 * Amazon Route53, with an AWS access key that can change the hosted zones' records. Certbot's plugin reads the key
 * from the environment, and waits for Route53 to report the change has reached its DNS servers, so there's no
 * credentials file or propagation time.
 */
final readonly class Route53DnsProvider implements DnsProviderInterface
{
    use DnsProviderNameTrait;

    private string $m_name;
    private string $m_accessKeyId;
    private string $m_secretAccessKey;


    /**
     * @param string $name - the name the config's sites use to refer to it.
     * @param string $accessKeyId - the AWS access key's ID.
     * @param string $secretAccessKey - the AWS access key's secret.
     * @throws InvalidConfigException - if any of them isn't valid.
     */
    public function __construct(string $name, string $accessKeyId, string $secretAccessKey)
    {
        self::assertValidName($name);
        self::assertValidCredential($name, $accessKeyId, "AWS access key ID");
        self::assertValidCredential($name, $secretAccessKey, "AWS secret access key");
        $this->m_name = $name;
        $this->m_accessKeyId = $accessKeyId;
        $this->m_secretAccessKey = $secretAccessKey;
    }


    public function writeCredentialsFile(string $directory): void
    {
        # Nothing to write, as the plugin reads the key from the environment (see getCertbotEnvironment()).
    }


    public function getCertbotArguments(string $credentialsDirectory): array
    {
        return ["--dns-route53"];
    }


    public function getCertbotEnvironment(): array
    {
        return [
            "AWS_ACCESS_KEY_ID" => $this->m_accessKeyId,
            "AWS_SECRET_ACCESS_KEY" => $this->m_secretAccessKey,
        ];
    }


    # Accessors
    public function getName(): string { return $this->m_name; }
    public function getType(): DnsProviderTypeEnum { return DnsProviderTypeEnum::AWS_ROUTE53; }
}

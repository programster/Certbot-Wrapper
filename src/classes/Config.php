<?php

namespace Programster\CertbotWrapper;

use Programster\CertbotWrapper\DnsProviders\AbstractTokenDnsProvider;
use Programster\CertbotWrapper\DnsProviders\CloudflareDnsProvider;
use Programster\CertbotWrapper\DnsProviders\DigitalOceanDnsProvider;
use Programster\CertbotWrapper\DnsProviders\DnsProviderEntry;
use Programster\CertbotWrapper\DnsProviders\DnsProviderInterface;
use Programster\CertbotWrapper\DnsProviders\DnsProviderMap;
use Programster\CertbotWrapper\DnsProviders\Route53DnsProvider;
use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;
use Programster\CertbotWrapper\Enums\KeyTypeEnum;
use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

/**
 * The YAML config: who Let's Encrypt emails, the type of key, how many certificates to fetch at once, and the sites.
 * Everything in it is checked before anything is fetched, so a mistake stops the run where it's reported, rather than
 * part way through.
 */
final readonly class Config
{
    public const int DEFAULT_MAX_PARALLEL = 5;
    public const int MAX_PARALLEL_LIMIT = 20;

    private string $m_email;
    private KeyTypeEnum $m_keyType;
    private int $m_maxParallel;
    private SiteCollection $m_sites;


    /**
     * @param string $email - the email Let's Encrypt sends expiry warnings to.
     *
     * @param KeyTypeEnum $keyType - the type of key every certificate is given.
     *
     * @param int $maxParallel - how many certificates to fetch at once, from 1 to MAX_PARALLEL_LIMIT.
     *
     * @param SiteCollection $sites - the certificates to fetch. There must be at least one, no two can share a
     * destFolder (or the name certbot gives it), and no two can be for the same set of domains, as each would be a
     * separate certificate counting towards Let's Encrypt's limit of 5 a week for the same set.
     *
     * @throws InvalidConfigException - if any of them isn't valid.
     */
    public function __construct(string $email, KeyTypeEnum $keyType, int $maxParallel, SiteCollection $sites)
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false)
        {
            throw new InvalidConfigException("The email \"{$email}\" isn't a valid email address.");
        }

        if ($maxParallel < 1 || $maxParallel > self::MAX_PARALLEL_LIMIT)
        {
            throw new InvalidConfigException("maxParallel must be from 1 to " . self::MAX_PARALLEL_LIMIT . ".");
        }

        if (count($sites) === 0)
        {
            throw new InvalidConfigException("There are no sites, so there's nothing to fetch.");
        }

        $foldersByCertName = [];
        $foldersByDomainSet = [];

        foreach ($sites as $site)
        {
            $certName = $site->getCertName();
            $domainSet = $site->getDomainSetKey();
            $folder = $site->getDestFolder();

            if (array_key_exists($certName, $foldersByCertName) === true)
            {
                $other = $foldersByCertName[$certName];
                $clash = "The destFolders \"{$other}\" and \"{$folder}\" would share certbot's name \"{$certName}\"";
                throw new InvalidConfigException("{$clash}. Rename one of them.");
            }

            if (array_key_exists($domainSet, $foldersByDomainSet) === true)
            {
                $other = $foldersByDomainSet[$domainSet];
                $clash = "The sites \"{$other}\" and \"{$folder}\" are for the same domains";
                throw new InvalidConfigException("{$clash}, so would get the same certificate. Remove one of them.");
            }

            $foldersByCertName[$certName] = $folder;
            $foldersByDomainSet[$domainSet] = $folder;
        }

        $this->m_email = $email;
        $this->m_keyType = $keyType;
        $this->m_maxParallel = $maxParallel;
        $this->m_sites = $sites;
    }


    /**
     * Create the config from a YAML file.
     *
     * @param string $path - the YAML file.
     *
     * @param array<string, string> $environment - the environment variables the DNS providers' credentials are read
     * from, e.g. getenv().
     *
     * @return Config
     *
     * @throws InvalidConfigException - if the file can't be read, or anything in it isn't valid.
     */
    public static function createFromYamlFile(string $path, array $environment): Config
    {
        $yaml = (is_file($path) === true) ? file_get_contents($path) : false;

        if ($yaml === false)
        {
            throw new InvalidConfigException("Couldn't read the YAML config file at {$path}.");
        }

        return self::createFromYaml($yaml, $environment);
    }


    /**
     * Create the config from YAML.
     *
     * @param string $yaml - the YAML.
     *
     * @param array<string, string> $environment - the environment variables the DNS providers' credentials are read
     * from, e.g. getenv().
     *
     * @return Config
     *
     * @throws InvalidConfigException - if anything in it isn't valid, including a setting that isn't known (e.g. a
     * misspelt one), a DNS provider no site uses, or an environment variable that isn't set.
     */
    public static function createFromYaml(string $yaml, array $environment): Config
    {
        $parsed = (trim($yaml) === "") ? false : @yaml_parse($yaml);

        if (is_array($parsed) === false || array_is_list($parsed) === true)
        {
            throw new InvalidConfigException("The config is empty, isn't valid YAML, or isn't a set of settings.");
        }

        $upgradeHelp = "See \"Upgrading to 2.0.0\" in the README.";

        foreach (["dnsProvider", "propagationTime"] as $oldSetting)
        {
            if (array_key_exists($oldSetting, $parsed) === true)
            {
                throw new InvalidConfigException("{$oldSetting} was replaced in 2.0.0. {$upgradeHelp}");
            }
        }

        $where = "the config";
        self::assertKnownSettings($parsed, $where, "email", "keyType", "maxParallel", "dnsProviders", "sites");
        $email = self::readString($parsed, "email", $where);

        if (array_key_exists("keyType", $parsed) === true)
        {
            $keyTypeValue = self::readString($parsed, "keyType", $where);
            $keyType = KeyTypeEnum::tryFrom($keyTypeValue) ?? self::throwNotOneOf("keyType", KeyTypeEnum::cases());
        }
        else
        {
            $keyType = KeyTypeEnum::ECDSA_384;
        }

        if (array_key_exists("maxParallel", $parsed) === true)
        {
            $maxParallel = self::readInt($parsed, "maxParallel", $where);
        }
        else
        {
            $maxParallel = self::DEFAULT_MAX_PARALLEL;
        }

        $providers = self::readDnsProviders($parsed, $environment);
        $sites = self::readSites($parsed, $providers);
        return new Config($email, $keyType, $maxParallel, $sites);
    }


    /**
     * Read the dnsProviders list into providers by name, reading each one's credentials from the environment.
     * @param array<mixed> $config
     * @param array<string, string> $environment
     * @throws InvalidConfigException
     */
    private static function readDnsProviders(array $config, array $environment): DnsProviderMap
    {
        $list = self::readList($config, "dnsProviders", "the config");
        $entries = [];
        $names = [];
        $number = 0;

        foreach ($list as $details)
        {
            $number++;
            $where = "DNS provider {$number}";

            if (is_array($details) === false || array_is_list($details) === true)
            {
                throw new InvalidConfigException("{$where} in dnsProviders isn't a set of settings.");
            }

            $name = self::readString($details, "name", $where);
            $where = "the DNS provider \"{$name}\"";

            if (in_array($name, $names, true) === true)
            {
                throw new InvalidConfigException("There are two DNS providers named \"{$name}\". Rename one of them.");
            }

            foreach (["apiKey", "apiKeyId"] as $oldSetting)
            {
                if (array_key_exists($oldSetting, $details) === true)
                {
                    $help = "Put it in an environment variable, and name that here instead (see the README)";
                    $problem = "{$where} has {$oldSetting}, which can't be in the config";
                    throw new InvalidConfigException("{$problem}. {$help}.");
                }
            }

            $typeValue = self::readString($details, "type", $where);
            $types = DnsProviderTypeEnum::cases();
            $type = DnsProviderTypeEnum::tryFrom($typeValue) ?? self::throwNotOneOf("type", $types);
            $provider = self::createDnsProvider($type, $name, $details, $environment, $where);
            $names[] = $name;
            $entries[] = DnsProviderEntry::createUsingProvider($provider);
        }

        return new DnsProviderMap(...$entries);
    }


    /**
     * Create a DNS provider of the given type from its settings, reading its credentials from the environment.
     * @param array<mixed> $details
     * @param array<string, string> $environment
     * @throws InvalidConfigException
     */
    private static function createDnsProvider(
        DnsProviderTypeEnum $type,
        string $name,
        array $details,
        array $environment,
        string $where
    ): DnsProviderInterface
    {
        if ($type === DnsProviderTypeEnum::AWS_ROUTE53)
        {
            self::assertKnownSettings($details, $where, "name", "type", "accessKeyIdEnvVar", "secretAccessKeyEnvVar");
            $accessKeyId = self::readEnvironmentVariable($details, "accessKeyIdEnvVar", $environment, $where);
            $secret = self::readEnvironmentVariable($details, "secretAccessKeyEnvVar", $environment, $where);
            $provider = new Route53DnsProvider($name, $accessKeyId, $secret);
        }
        else
        {
            self::assertKnownSettings($details, $where, "name", "type", "tokenEnvVar", "propagationTime");
            $token = self::readEnvironmentVariable($details, "tokenEnvVar", $environment, $where);

            if (array_key_exists("propagationTime", $details) === true)
            {
                $propagationSeconds = self::readInt($details, "propagationTime", $where);
            }
            else
            {
                $propagationSeconds = AbstractTokenDnsProvider::DEFAULT_PROPAGATION_SECONDS;
            }

            $provider = match ($type) {
                DnsProviderTypeEnum::CLOUDFLARE => new CloudflareDnsProvider($name, $token, $propagationSeconds),
                DnsProviderTypeEnum::DIGITAL_OCEAN => new DigitalOceanDnsProvider($name, $token, $propagationSeconds),
            };
        }

        return $provider;
    }


    /**
     * Read the sites list, looking up each one's DNS provider by name.
     * @param array<mixed> $config
     * @throws InvalidConfigException - if a site isn't valid, names a provider that doesn't exist, or a provider
     * isn't used by any site.
     */
    private static function readSites(array $config, DnsProviderMap $providers): SiteCollection
    {
        $list = self::readList($config, "sites", "the config");
        $sites = [];
        $usedProviderNames = [];
        $number = 0;

        foreach ($list as $details)
        {
            $number++;
            $where = "site {$number}";

            if (is_array($details) === false || array_is_list($details) === true)
            {
                throw new InvalidConfigException("Site {$number} in sites isn't a set of settings.");
            }

            self::assertKnownSettings($details, $where, "destFolder", "dnsProvider", "domains");
            $destFolder = self::readString($details, "destFolder", $where);
            $where = "the site \"{$destFolder}\"";
            $providerName = self::readString($details, "dnsProvider", $where);

            if ($providers->containsKey($providerName) === false)
            {
                $names = implode(", ", $providers->keys());
                $known = "The DNS providers are: {$names}";
                $problem = "{$where} uses the DNS provider \"{$providerName}\", which doesn't exist";
                throw new InvalidConfigException("{$problem}. {$known}.");
            }

            $domains = self::readList($details, "domains", $where);

            foreach ($domains as $domain)
            {
                if (is_string($domain) === false)
                {
                    throw new InvalidConfigException("{$where} has a domain that isn't text.");
                }
            }

            $sites[] = new Site($destFolder, $providers->get($providerName), ...$domains);
            $usedProviderNames[$providerName] = true;
        }

        # A provider no site uses would do nothing, so it's refused, rather than leaving its credentials unused.
        foreach ($providers->keys() as $providerName)
        {
            if (array_key_exists($providerName, $usedProviderNames) === false)
            {
                $help = "Remove it, or use it in a site";
                $problem = "The DNS provider \"{$providerName}\" isn't used by any site";
                throw new InvalidConfigException("{$problem}. {$help}.");
            }
        }

        return new SiteCollection(...$sites);
    }


    /**
     * Settings starting with "x-" are ignored, for other tools that read the same config (e.g. an ID of their own for
     * each site), as Docker Compose does.
     *
     * @param array<mixed> $settings
     *
     * @throws InvalidConfigException - if $settings has a setting that isn't one of $known, and doesn't start with
     * "x-", e.g. a misspelt one, which would otherwise be silently ignored.
     */
    private static function assertKnownSettings(array $settings, string $where, string ...$known): void
    {
        foreach (array_keys($settings) as $setting)
        {
            $isExtension = (is_string($setting) === true && str_starts_with($setting, "x-") === true);

            if ($isExtension === false && in_array($setting, $known, true) === false)
            {
                $allowed = implode(", ", $known);
                $problem = "{$where} has \"{$setting}\", which isn't a setting";
                $extensions = "or settings of your own starting with x-";
                throw new InvalidConfigException("{$problem}. It can have: {$allowed}, {$extensions}.");
            }
        }
    }


    /**
     * @param array<mixed> $settings
     * @throws InvalidConfigException - if the setting is missing, isn't text, or is empty.
     */
    private static function readString(array $settings, string $key, string $where): string
    {
        $value = $settings[$key] ?? null;

        if (is_string($value) === false || trim($value) === "")
        {
            throw new InvalidConfigException("{$where} needs {$key}, as text.");
        }

        return $value;
    }


    /**
     * @param array<mixed> $settings
     * @throws InvalidConfigException - if the setting is missing, or isn't a whole number.
     */
    private static function readInt(array $settings, string $key, string $where): int
    {
        $value = $settings[$key] ?? null;

        if (is_int($value) === false)
        {
            throw new InvalidConfigException("{$where}'s {$key} must be a whole number.");
        }

        return $value;
    }


    /**
     * @param array<mixed> $settings
     * @return list<mixed>
     * @throws InvalidConfigException - if the setting is missing, isn't a list, or is empty.
     */
    private static function readList(array $settings, string $key, string $where): array
    {
        $value = $settings[$key] ?? null;

        if (is_array($value) === false || array_is_list($value) === false || count($value) === 0)
        {
            throw new InvalidConfigException("{$where} needs {$key}, as a list with at least one item.");
        }

        return $value;
    }


    /**
     * Read a credential from the environment variable a setting names.
     * @param array<mixed> $settings
     * @param array<string, string> $environment
     * @throws InvalidConfigException - if the setting isn't a valid variable name, or the variable isn't set.
     */
    private static function readEnvironmentVariable(
        array $settings,
        string $key,
        array $environment,
        string $where
    ): string
    {
        $variableName = self::readString($settings, $key, $where);

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $variableName) !== 1)
        {
            throw new InvalidConfigException("{$where}'s {$key}, \"{$variableName}\", isn't a valid variable name.");
        }

        $value = $environment[$variableName] ?? "";

        if (trim($value) === "")
        {
            $help = "Pass it to the container, e.g. --env {$variableName}";
            $problem = "{$where} needs the environment variable {$variableName}, which isn't set";
            throw new InvalidConfigException("{$problem}. {$help}.");
        }

        return $value;
    }


    /**
     * @param list<\BackedEnum> $cases
     * @throws InvalidConfigException - always, listing the allowed values.
     */
    private static function throwNotOneOf(string $setting, array $cases): never
    {
        $values = implode(", ", array_column($cases, "value"));
        throw new InvalidConfigException("{$setting} must be one of: {$values}.");
    }


    # Accessors
    public function getEmail(): string { return $this->m_email; }
    public function getKeyType(): KeyTypeEnum { return $this->m_keyType; }
    public function getMaxParallel(): int { return $this->m_maxParallel; }
    public function getSites(): SiteCollection { return $this->m_sites; }
}

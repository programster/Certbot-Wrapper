<?php

/*
 * Tests reading and checking the YAML config, including every mistake it should refuse.
 */

use Programster\CertbotWrapper\Config;
use Programster\CertbotWrapper\DnsProviders\CloudflareDnsProvider;
use Programster\CertbotWrapper\DnsProviders\Route53DnsProvider;
use Programster\CertbotWrapper\Enums\KeyTypeEnum;
use Programster\CertbotWrapper\Exceptions\InvalidConfigException;
use Programster\CertbotWrapper\Site;
use Programster\CertbotWrapper\SiteCollection;
use Programster\CertbotWrapper\Testing\SmokeTest;

/** @var SmokeTest $smoke */

$environment = ["CF_TOKEN" => "cf-secret", "AWS_ID" => "aws-id", "AWS_SECRET" => "aws-secret"];

$validYaml = <<<YAML
email: admin@example.com
dnsProviders:
  - name: cf
    type: cloudflare
    tokenEnvVar: CF_TOKEN
    propagationTime: 15
  - name: aws
    type: route53
    accessKeyIdEnvVar: AWS_ID
    secretAccessKeyEnvVar: AWS_SECRET
sites:
  - destFolder: example
    dnsProvider: cf
    domains:
      - Example.com
      - "*.example.com"
  - destFolder: some/path/other
    dnsProvider: aws
    domains:
      - other.org
YAML;

$readsValidConfig = function () use ($validYaml, $environment): void {
    $config = Config::createFromYaml($validYaml, $environment);
    assert($config->getEmail() === "admin@example.com");
    assert($config->getKeyType() === KeyTypeEnum::ECDSA_384, "keyType defaults to ecdsa-384");
    assert($config->getMaxParallel() === Config::DEFAULT_MAX_PARALLEL);
    assert(count($config->getSites()) === 2);
    $first = $config->getSites()[0];
    $second = $config->getSites()[1];
    assert($first->getDomains() === ["example.com", "*.example.com"], "domains are lower-cased");
    assert($first->getDnsProvider() instanceof CloudflareDnsProvider);
    assert($first->getDnsProvider()->getPropagationSeconds() === 15);
    assert($second->getCertName() === "some_path_other");
    assert($second->getDnsProvider() instanceof Route53DnsProvider);
    $expectedEnvironment = ["AWS_ACCESS_KEY_ID" => "aws-id", "AWS_SECRET_ACCESS_KEY" => "aws-secret"];
    assert($second->getDnsProvider()->getCertbotEnvironment() === $expectedEnvironment);
};

$smoke->run("Config: reads a valid config", $readsValidConfig);

$readsOptionalSettings = function () use ($validYaml, $environment): void {
    $yaml = "keyType: rsa-4096\nmaxParallel: 12\n" . $validYaml;
    $config = Config::createFromYaml($yaml, $environment);
    assert($config->getKeyType() === KeyTypeEnum::RSA_4096);
    assert($config->getMaxParallel() === 12);
};

$smoke->run("Config: reads keyType and maxParallel", $readsOptionalSettings);

$ignoresExtensions = function () use ($validYaml, $environment): void {
    $yaml = str_replace(
        ["email:", "    type: cloudflare", "  - destFolder: example"],
        [
            "x-note: anything\nemail:",
            "    type: cloudflare\n    x-account: main",
            "  - x-id: 123\n    destFolder: example",
        ],
        $validYaml
    );

    assert($yaml !== $validYaml);
    $config = Config::createFromYaml($yaml, $environment);
    assert(count($config->getSites()) === 2);
};

$smoke->run("Config: ignores settings starting with x-", $ignoresExtensions);

$readsExample = function (): void {
    $environment = [
        "DIGITALOCEAN_TOKEN" => "a",
        "CLOUDFLARE_API_TOKEN" => "b",
        "AWS_ACCESS_KEY_ID" => "c",
        "AWS_SECRET_ACCESS_KEY" => "d",
    ];

    $config = Config::createFromYamlFile("/home/admin/config.yaml.example", $environment);
    assert(count($config->getSites()) === 3);
};

$smoke->run("Config: config.yaml.example is valid", $readsExample);

# Each mistake: the changes that make it in the valid config (or, for the first two, the whole config instead), and
# part of the message it should be refused with.
$mistakes = [
    "empty file" => [
        [],
        "",
        "isn't valid YAML",
    ],
    "a list, not settings" => [
        [],
        "- a\n- b\n",
        "isn't a set of settings",
    ],
    "a misspelt setting" => [
        ["email:" => "emial:"],
        null,
        "\"emial\", which isn't a setting",
    ],
    "no email" => [
        ["email: admin@example.com\n" => ""],
        null,
        "needs email",
    ],
    "a bad email" => [
        ["admin@example.com" => "not-an-email"],
        null,
        "isn't a valid email address",
    ],
    "the old dnsProvider" => [
        ["dnsProviders:" => "dnsProvider:\n  name: cf\ndnsProviders:"],
        null,
        "Upgrading to 2.0.0",
    ],
    "the old propagationTime" => [
        ["email:" => "propagationTime: 15\nemail:"],
        null,
        "Upgrading to 2.0.0",
    ],
    "an unknown keyType" => [
        ["email:" => "keyType: ec384\nemail:"],
        null,
        "keyType must be one of: ecdsa-256",
    ],
    "maxParallel 0" => [
        ["email:" => "maxParallel: 0\nemail:"],
        null,
        "maxParallel must be from 1 to 20",
    ],
    "maxParallel 21" => [
        ["email:" => "maxParallel: 21\nemail:"],
        null,
        "maxParallel must be from 1 to 20",
    ],
    "maxParallel as text" => [
        ["email:" => "maxParallel: lots\nemail:"],
        null,
        "must be a whole number",
    ],
    "an unknown provider type" => [
        ["type: cloudflare" => "type: godaddy"],
        null,
        "type must be one of: cloudflare",
    ],
    "two providers with one name" => [
        ["name: aws" => "name: cf"],
        null,
        "two DNS providers named \"cf\"",
    ],
    "an API key in the config" => [
        ["tokenEnvVar: CF_TOKEN" => "apiKey: abc"],
        null,
        "has apiKey, which can't be",
    ],
    "an unset environment variable" => [
        ["CF_TOKEN" => "NOT_SET"],
        null,
        "NOT_SET, which isn't set",
    ],
    "a bad variable name" => [
        ["tokenEnvVar: CF_TOKEN" => "tokenEnvVar: 1-BAD"],
        null,
        "isn't a valid variable name",
    ],
    "propagationTime on Route53" => [
        ["AWS_SECRET\n" => "AWS_SECRET\n    propagationTime: 5\n"],
        null,
        "\"propagationTime\", which isn't a setting",
    ],
    "propagationTime 0" => [
        ["propagationTime: 15" => "propagationTime: 0"],
        null,
        "propagationTime must be from 1",
    ],
    "a site using a missing provider" => [
        ["dnsProvider: aws" => "dnsProvider: gcp"],
        null,
        "\"gcp\", which doesn't exist",
    ],
    "a provider no site uses" => [
        ["dnsProvider: aws" => "dnsProvider: cf"],
        null,
        "\"aws\" isn't used by any site",
    ],
    "a site with no domains" => [
        ["    domains:\n      - other.org" => "    domains: []"],
        null,
        "needs domains",
    ],
    "a site with no destFolder" => [
        ["  - destFolder: example\n    dnsProvider: cf" => "  - dnsProvider: cf"],
        null,
        "needs destFolder",
    ],
    "a destFolder leading outside" => [
        ["destFolder: some/path/other" => "destFolder: a/../../etc"],
        null,
        "can only have letters",
    ],
    "a domain that isn't one" => [
        ["other.org" => "not a domain"],
        null,
        "which isn't a domain",
    ],
    "a domain listed twice" => [
        ["- \"*.example.com\"" => "- EXAMPLE.com"],
        null,
        "lists \"example.com\" twice",
    ],
    "two sites for the same domains" => [
        ["      - other.org" => "      - example.com\n      - \"*.example.com\""],
        null,
        "are for the same domains",
    ],
    "two folders with one certbot name" => [
        ["destFolder: some/path/other" => "destFolder: example/"],
        null,
        "would share certbot's name",
    ],
];

foreach ($mistakes as $name => [$replacements, $wholeYaml, $messagePart])
{
    $yaml = $wholeYaml ?? str_replace(array_keys($replacements), array_values($replacements), $validYaml);

    $refusesMistake = function () use ($yaml, $environment, $messagePart, $validYaml): void {
        assert($yaml !== $validYaml, "The test didn't change the config");

        $createConfig = function () use ($yaml, $environment): void {
            Config::createFromYaml($yaml, $environment);
        };

        SmokeTest::assertThrows($createConfig, InvalidConfigException::class, $messagePart);
    };

    $smoke->run("Config: refuses {$name}", $refusesMistake);
}

$refusesNoSites = function (): void {
    $createConfig = function (): void {
        new Config("admin@example.com", KeyTypeEnum::ECDSA_384, 5, new SiteCollection());
    };

    SmokeTest::assertThrows($createConfig, InvalidConfigException::class, "There are no sites");
};

$smoke->run("Config: refuses no sites", $refusesNoSites);

$refusesBadCredentials = function (): void {
    $lineBreak = function (): void {
        new CloudflareDnsProvider("cf", "token\ndns_cloudflare_email = x");
    };

    $badName = function (): void {
        new Route53DnsProvider("my provider", "id", "secret");
    };

    $noDomains = function (): void {
        new Site("example", new CloudflareDnsProvider("cf", "token"));
    };

    SmokeTest::assertThrows($lineBreak, InvalidConfigException::class, "has a line break");
    SmokeTest::assertThrows($badName, InvalidConfigException::class, "can only have letters");
    SmokeTest::assertThrows($noDomains, InvalidConfigException::class, "needs a list of the domains");
};

$smoke->run("Config: providers and sites refuse bad values where they're made", $refusesBadCredentials);

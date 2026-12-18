<?php

/*
 * Fetches (or renews) the TLS certificates in the YAML config with certbot, and copies them into /tls-certs. Exits
 * with 1 if the config isn't valid, or any certificate failed.
 */

use Programster\CertbotWrapper\CertbotRunner;
use Programster\CertbotWrapper\Config;
use Programster\CertbotWrapper\Exceptions\CertbotFailedException;
use Programster\CertbotWrapper\Exceptions\InvalidConfigException;

require_once(__DIR__ . '/vendor/autoload.php');


/**
 * @param list<string> $arguments - the command line's arguments, which must be just the path to the YAML config.
 */
function main(array $arguments): void
{
    if (count($arguments) !== 2)
    {
        fail("Missing expected path to the YAML config file." . PHP_EOL);
    }

    try
    {
        $config = Config::createFromYamlFile($arguments[1], getenv());
    }
    catch (InvalidConfigException $e)
    {
        fail("Invalid config: " . $e->getMessage() . PHP_EOL);
    }

    $runner = new CertbotRunner("/usr/local/bin/certbot", "/letsencrypt", "/tls-certs", "admin");

    try
    {
        $failedSites = $runner->fetchCertificates($config);
    }
    catch (CertbotFailedException $e)
    {
        fail($e->getMessage() . PHP_EOL);
    }

    if (count($failedSites) > 0)
    {
        $folders = [];

        foreach ($failedSites as $site)
        {
            $folders[] = $site->getDestFolder();
        }

        fail("Done, but " . count($folders) . " certificate(s) failed: " . implode(", ", $folders) . PHP_EOL);
    }

    print "Done." . PHP_EOL;
}


/**
 * Print an error, and exit with 1, so whatever ran this can tell it failed. (PHP's die() with a message exits with 0.)
 */
function fail(string $message): never
{
    fwrite(STDERR, $message);
    exit(1);
}


main($argv);

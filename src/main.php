<?php

use Programster\CoreLibs\Filesystem;

require_once(__DIR__ . '/vendor/autoload.php');
require_once(__DIR__ . '/DnsProviderEnum.php');
require_once(__DIR__ . '/KeyTypeEnum.php');




function main(string $configFilepath)
{
    if (file_exists($configFilepath) === false)
    {
        fail("Missing required JSON config file at: {$configFilepath}" . PHP_EOL);
    }

    $rawConfigContent = file_get_contents($configFilepath);

    if (empty($rawConfigContent))
    {
        fail("Config file is empty."  . PHP_EOL);
    }

    $content = yaml_parse($rawConfigContent);

    if ($content === false)
    {
        fail("Config file is not valid YAML."  . PHP_EOL);
    }

    if (array_key_exists('sites', $content) === false)
    {
        fail("Missing required sites array in YAML config."  . PHP_EOL);
    }

    if (array_key_exists('dnsProvider', $content) === false)
    {
        fail("Missing required dnsProvider in YAML config."  . PHP_EOL);
    }

    $dnsProviderDetails = $content['dnsProvider'];

    if (array_key_exists('name', $dnsProviderDetails) === false)
    {
        fail("Missing required name in dnsProvider details of YAML config."  . PHP_EOL);
    }

    if (array_key_exists('apiKey', $dnsProviderDetails) === false)
    {
        fail("Missing required apiKey in dnsProvider details of YAML config."  . PHP_EOL);
    }

    if (array_key_exists('email', $content) === false)
    {
        fail("Missing required 'email' YAML config. This needs to be the email that should get notified of certificates expiring. E.g. it.admin@irap.org"  . PHP_EOL);
    }

    $propagationTime = (array_key_exists('propagationTime', $content)) ? intval($content['propagationTime']) : 30;

    try
    {
        $provider = DnsProviderEnum::from(strtolower($content['dnsProvider']['name']));
    }
    catch (Exception)
    {
        $names = array_column(DnsProviderEnum::cases(), 'name');
        fail("Invalid provider name provided. Must be one of: " . implode(", ", $names) . PHP_EOL);
    }


    $keyTypeOptions = createKeyTypeOptions($content, $provider);
    $apiKey = $content['dnsProvider']['apiKey'];
    $apiKeyId = (array_key_exists('apiKeyId', $content['dnsProvider'])) ? $content['dnsProvider']['apiKeyId'] : null;

    $email = $content['email'];
    $sites = $content['sites'];


    # Each site's certificate gets a name of its own in certbot (its "lineage"), made from its destFolder, so it's always
    # copied from the right folder in /letsencrypt/live. Without one, certbot names it after its first domain, adding
    # -0001 and so on when that's taken, e.g. "*.stuart.page" became stuart.page-0001, as the plain stuart.page
    # certificate already had stuart.page, so the plain one was copied in place of the wildcard.
    $certNames = [];
    $numFailed = 0;

    foreach ($sites as $siteConfig)
    {
        if (array_key_exists('destFolder', $siteConfig) === true)
        {
            $certName = createCertName($siteConfig['destFolder']);

            if (array_key_exists($certName, $certNames) === true)
            {
                $otherFolder = $certNames[$certName];
                fail("The destFolders \"{$otherFolder}\" and \"{$siteConfig['destFolder']}\" would share certbot's name \"{$certName}\". Rename one of them." . PHP_EOL);
            }

            $certNames[$certName] = $siteConfig['destFolder'];
        }
    }

    // create the certbot creds ini file for re-use.
    $credentialsFileLocation = '/credentials/certbot-creds.ini'; # must be within /credentials folder as is volume

    # Created readable only by its owner from the start, so the API key is never readable by anyone else, even briefly.
    $previousUmask = umask(0077);
    $provider->createCredentialsFile($credentialsFileLocation, $apiKey, $apiKeyId);
    umask($previousUmask);
    chmod($credentialsFileLocation, 0600);

    # Deleted however this ends, even when it stops on an error, so the API key isn't left in the credentials volume.
    $deleteCredentialsFile = function () use ($credentialsFileLocation) : void {
        if (file_exists($credentialsFileLocation) === true)
        {
            unlink($credentialsFileLocation);
        }
    };

    register_shutdown_function($deleteCredentialsFile);


    foreach ($sites as $siteConfig)
    {
        $skipSite = false;

        if (array_key_exists('destFolder', $siteConfig) === false)
        {
            print "Missing required 'destFolder' array in site config for " . print_r($siteConfig, true) . " so skipping..." . PHP_EOL;
            $skipSite = true;
        }

        if (array_key_exists('domains', $siteConfig) === false)
        {
            print "Missing required 'domains' array in site config for " . print_r($siteConfig, true) . " so skipping..." . PHP_EOL;
            $skipSite = true;
        }

        if ($skipSite === false)
        {
            $destFolder = $siteConfig['destFolder'];
            $domains = $siteConfig['domains'];

            if (is_array($domains) === false || count($domains) === 0)
            {
                print "Domains needs to be an array of domains the SSL certificate is for. Erroneous site config:" . print_r($siteConfig, true) . PHP_EOL;
                print "skipping..." . PHP_EOL;
            }
            else
            {
                $certName = createCertName($destFolder);
                $domainsString = implode(",", $domains);

                $certbotOptions =
                    ' certonly'
                    . ' --non-interactive'
                    . ' --cert-name ' . escapeshellarg($certName)
                    . ' --email ' . escapeshellarg($email)
                    . ' --agree-tos'
                    . ' --no-eff-email'
                    . ' --keep-until-expiring'
                    . ' -d ' . escapeshellarg($domainsString)
                    . $keyTypeOptions;

                switch ($provider) {
                    case DnsProviderEnum::DIGITAL_OCEAN:
                    case DnsProviderEnum::CLOUDFLARE:
                    {
                        $command =
                            '/usr/bin/docker run'
                            . ' --rm'
                            . ' --name certbot'
                            . ' --volume credentials:/credentials' # must use named volumes as using dind
                            . ' --volume letsencrypt:/etc/letsencrypt' # must use named volumes as using dind
                            . " certbot/dns-{$provider->value}"
                            . $certbotOptions
                            . " --dns-{$provider->value}"
                            . " --dns-{$provider->value}-credentials " . escapeshellarg($credentialsFileLocation)
                            . " --dns-{$provider->value}-propagation-seconds {$propagationTime}";
                    }
                    break;

                    # The AWS key is read from the credentials file (an AWS shared credentials file), never passed on
                    # the command line, where anyone on the host could see it in the process list.
                    case DnsProviderEnum::AWS_ROUTE53:
                    {
                        $command =
                            '/usr/bin/docker run'
                            . ' --rm'
                            . ' --name certbot'
                            . ' --env AWS_SHARED_CREDENTIALS_FILE=' . escapeshellarg($credentialsFileLocation)
                            . ' --volume credentials:/credentials' # must use named volumes as using dind
                            . ' --volume letsencrypt:/etc/letsencrypt' # must use named volumes as using dind
                            . " certbot/dns-{$provider->value}"
                            . $certbotOptions
                            . " --dns-{$provider->value}";
                    }
                    break;

                    default:
                    {
                        throw new Exception("Unknown DNS provider: " . $provider->value);
                    }
                }

                passthru($command, $exitCode);

                if ($exitCode !== 0)
                {
                    print "Certbot failed for {$destFolder}, so its files in /tls-certs were left as they were." . PHP_EOL;
                    $numFailed++;
                }
                else
                {
                    copyCertificateFiles($certName, $destFolder);
                }
            }
        }
    }

    if ($numFailed > 0)
    {
        print "Done, but {$numFailed} certificate(s) failed." . PHP_EOL;
        exit(1);
    }

    print "Done." . PHP_EOL;
}


/**
 * Print an error, and exit with 1, so whatever ran this can tell it failed. (PHP's die() with a message exits with 0.)
 */
function fail(string $message) : never
{
    fwrite(STDERR, $message);
    exit(1);
}


/**
 * Create certbot's options for the type of key to give each certificate, from keyType in the YAML config, failing if
 * it isn't one of KeyTypeEnum's values.
 *
 * @param array<mixed> $config - the parsed YAML config.
 *
 * @param DnsProviderEnum $provider - the DNS provider, as Route53 certificates are RSA when keyType isn't set.
 *
 * @return string - the options, each with a space in front of it, or "" to leave it to certbot.
 */
function createKeyTypeOptions(array $config, DnsProviderEnum $provider) : string
{
    if (array_key_exists('keyType', $config) === true)
    {
        $keyType = (is_string($config['keyType']) === true) ? KeyTypeEnum::tryFrom($config['keyType']) : null;

        if ($keyType === null)
        {
            $values = implode(", ", array_column(KeyTypeEnum::cases(), 'value'));
            fail("Invalid keyType in YAML config. Must be one of: {$values}" . PHP_EOL);
        }

        $options = $keyType->getCertbotOptions();
    }
    elseif ($provider === DnsProviderEnum::AWS_ROUTE53)
    {
        # Route53 certificates have always been asked for as RSA, so they stay that way unless keyType says otherwise.
        $options = " --key-type rsa";
    }
    else
    {
        # Certbot's own default: ECDSA P-384 for a new certificate, and the type it already has for an existing one.
        $options = "";
    }

    return $options;
}


/**
 * Create the name certbot gives a site's certificate (its "lineage", the folder in /letsencrypt/live), from the site's
 * destFolder, which can be a path, e.g. "some/long/path/myotherdomain" becomes "some_long_path_myotherdomain".
 */
function createCertName(string $destFolder) : string
{
    $certName = str_replace("/", "_", trim($destFolder, "/"));

    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $certName) !== 1)
    {
        fail("The destFolder \"{$destFolder}\" can only have letters, digits, dots, dashes, underscores and slashes." . PHP_EOL);
    }

    return $certName;
}


/**
 * Copy a certificate's files from certbot's folder for it into /tls-certs/<destFolder>, following certbot's links to
 * the real files, readable only by the admin user (who is the host's user, see remap-user.sh), as privkey.pem is the
 * private key.
 */
function copyCertificateFiles(string $certName, string $destFolder) : void
{
    $from = "/letsencrypt/live/{$certName}";
    $to = "/tls-certs/" . trim($destFolder, "/");
    Filesystem::mkdir($to);
    chown($to, "admin");
    chgrp($to, "admin");
    chmod($to, 0700);
    print "Copying {$from} to {$to}" . PHP_EOL;

    foreach (["cert.pem", "chain.pem", "fullchain.pem", "privkey.pem"] as $filename)
    {
        $source = realpath("{$from}/{$filename}");

        if ($source === false)
        {
            fail("Certbot succeeded, but there's no {$from}/{$filename}." . PHP_EOL);
        }

        $destination = "{$to}/{$filename}";
        $previousUmask = umask(0077);
        $copied = copy($source, $destination);
        umask($previousUmask);

        if ($copied === false)
        {
            fail("Couldn't copy {$source} to {$destination}." . PHP_EOL);
        }

        chmod($destination, 0600);
        chown($destination, "admin");
        chgrp($destination, "admin");
    }
}


if (count($argv) !== 2)
{
    fail("Missing expected path to the YAML config file." . PHP_EOL);
}

$configFilepath = $argv[1];
main($configFilepath);

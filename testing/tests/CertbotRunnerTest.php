<?php

/*
 * Tests fetching certificates in parallel, with testing/fake-certbot.sh standing in for certbot.
 */

use Programster\CertbotWrapper\CertbotRunner;
use Programster\CertbotWrapper\Config;
use Programster\CertbotWrapper\DnsProviders\CloudflareDnsProvider;
use Programster\CertbotWrapper\DnsProviders\Route53DnsProvider;
use Programster\CertbotWrapper\Enums\KeyTypeEnum;
use Programster\CertbotWrapper\Site;
use Programster\CertbotWrapper\SiteCollection;
use Programster\CoreLibs\Filesystem;
use Programster\CertbotWrapper\Testing\SmokeTest;

/** @var SmokeTest $smoke */

$fetchesInParallel = function (): void {
    $workDir = Filesystem::tmpDir("0700", true, "runner-test-");
    $letsEncryptDir = "{$workDir}/letsencrypt";
    $outputDir = "{$workDir}/tls-certs";
    $log = "{$workDir}/certbot.log";
    mkdir($letsEncryptDir);
    mkdir($outputDir);
    $cloudflare = new CloudflareDnsProvider("cf", "cf-secret", 10);
    $route53 = new Route53DnsProvider("aws", "aws-id", "aws-secret");
    $sites = [];

    for ($number = 1; $number <= 6; $number++)
    {
        $sites[] = new Site("group/site{$number}", $cloudflare, "site{$number}.example.com");
    }

    $sites[] = new Site("aws-site", $route53, "aws.example.com");
    $config = new Config("admin@example.com", KeyTypeEnum::ECDSA_384, 3, new SiteCollection(...$sites));
    putenv("FAKE_CERTBOT_LOG={$log}");
    putenv("FAKE_CERTBOT_SECONDS=1");
    putenv("FAKE_CERTBOT_FAIL=group_site4");
    $runner = new CertbotRunner("/home/admin/testing/fake-certbot.sh", $letsEncryptDir, $outputDir, "admin");
    $started = microtime(true);
    ob_start();
    $failed = $runner->fetchCertificates($config);
    $output = ob_get_clean();
    $seconds = microtime(true) - $started;
    putenv("FAKE_CERTBOT_FAIL");
    $logText = file_get_contents($log);

    # 7 sites of 1 second each, 3 at once, is 3 rounds, so about 3 seconds, rather than 7 one after another.
    assert($seconds >= 2.5 && $seconds < 5, "Took {$seconds} seconds, so they didn't run 3 at once");

    assert(count($failed) === 1 && $failed[0]->getDestFolder() === "group/site4", "Only site4 failed");
    assert(str_contains($output, "[group/site4] It hit a Let's Encrypt rate limit"), "The rate limit is named");
    assert(str_contains($output, "[group/site1] Successfully received certificate."), "Output is labelled by site");
    assert(substr_count($logText, "register ") === 1, "The account is registered once");
    assert(substr_count($logText, "--account fakeaccount") === 7, "Every site uses the shared account");
    assert(str_contains($logText, "--key-type ecdsa --elliptic-curve secp384r1"), "The key type is passed");
    assert(str_contains($logText, "--domains site1.example.com"), "The domains are passed");
    assert(str_contains($logText, "--dns-cloudflare-propagation-seconds 10"), "The propagation time is passed");
    assert(str_contains($logText, "credentials group_site1: 600 dns_cloudflare_api_token = cf-secret"));
    assert(str_contains($logText, "aws aws-site: aws-id aws-secret"), "Route53's key is in its environment");
    assert(str_contains($logText, "aws group_site1: none none"), "Other sites don't get the AWS key");
    assert(count(glob(sys_get_temp_dir() . "/credentials-*")) === 0, "The credentials files are deleted");

    $accountKey = "{$letsEncryptDir}/sites/group_site2/accounts/acme-v02.api.letsencrypt.org/directory/fakeaccount"
        . "/private_key.json";

    assert(is_file($accountKey) && (fileperms($accountKey) & 0777) === 0400, "The account is copied, kept private");

    foreach (["cert.pem", "chain.pem", "fullchain.pem", "privkey.pem"] as $filename)
    {
        $copied = "{$outputDir}/group/site1/{$filename}";
        assert(is_file($copied) && is_link($copied) === false, "{$filename} is copied as a file");
        assert((fileperms($copied) & 0777) === 0600, "{$filename} is readable only by its owner");
        assert(posix_getpwuid(fileowner($copied))["name"] === "admin", "{$filename} belongs to the output owner");
    }

    assert(file_get_contents("{$outputDir}/aws-site/privkey.pem") === "privkey for aws-site\n");
    assert((fileperms("{$outputDir}/group/site1") & 0777) === 0700, "Each site's folder is private");
    assert(is_dir("{$outputDir}/group/site4") === false, "A failed site's folder isn't touched");

    # A second run reuses the account, rather than registering another.
    ob_start();
    $runner->fetchCertificates($config);
    ob_end_clean();
    assert(substr_count(file_get_contents($log), "register ") === 1, "The account isn't registered again");
    Filesystem::deleteDir($workDir);
};

$smoke->run("CertbotRunner: fetches in parallel, with one account, and copies the files", $fetchesInParallel);

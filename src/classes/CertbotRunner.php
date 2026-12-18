<?php

namespace Programster\CertbotWrapper;

use Programster\CertbotWrapper\Exceptions\CertbotFailedException;
use Programster\CoreLibs\Exceptions\FilesystemException;
use Programster\CoreLibs\Filesystem;

/**
 * Fetches (or renews) the config's certificates with certbot, several at once, and copies each one certbot succeeds
 * with into the output folder.
 *
 * Certbot locks the folder it keeps its certificates in while it runs, so each site has a folder of its own (in
 * sites/ in the Let's Encrypt folder), letting them run at the same time. They all use one Let's Encrypt account,
 * registered in the Let's Encrypt folder itself, which is copied into each site's folder before it runs, as Let's
 * Encrypt only allows 10 new accounts per IP address every 3 hours.
 */
final readonly class CertbotRunner
{
    private const string ACCOUNTS_SUBFOLDER = "accounts/acme-v02.api.letsencrypt.org/directory";
    private const array CERTIFICATE_FILES = ["cert.pem", "chain.pem", "fullchain.pem", "privkey.pem"];

    private string $m_certbotPath;
    private string $m_letsEncryptDir;
    private string $m_outputDir;
    private string $m_outputOwner;


    /**
     * @param string $certbotPath - certbot's executable.
     *
     * @param string $letsEncryptDir - the folder certbot keeps its account and certificates in, between runs.
     *
     * @param string $outputDir - the folder each site's files are copied into, in its destFolder.
     *
     * @param string $outputOwner - the user (and group) the copied folders and files are given to, and are readable
     * only by, as privkey.pem is the private key.
     */
    public function __construct(string $certbotPath, string $letsEncryptDir, string $outputDir, string $outputOwner)
    {
        $this->m_certbotPath = $certbotPath;
        $this->m_letsEncryptDir = rtrim($letsEncryptDir, "/");
        $this->m_outputDir = rtrim($outputDir, "/");
        $this->m_outputOwner = $outputOwner;
    }


    /**
     * Fetch (or renew, when it's due) every site's certificate, up to the config's maxParallel at once, and copy each
     * one certbot succeeds with into the output folder. A site certbot fails for is reported, and its files are left
     * as they were. It isn't retried, as Let's Encrypt only allows 5 failed checks per domain an hour.
     *
     * @return SiteCollection - the sites certbot failed for.
     *
     * @throws CertbotFailedException - if the Let's Encrypt account couldn't be registered.
     */
    public function fetchCertificates(Config $config): SiteCollection
    {
        $accountId = $this->registerAccountIfNeeded($config);

        # The DNS providers' credentials files go in a folder only root can read, outside the Let's Encrypt volume,
        # deleted however this ends, so the keys are never left on disk.
        $credentialsDir = Filesystem::tmpDir("0700", true, "credentials-");

        $deleteCredentials = function () use ($credentialsDir): void {
            if (is_dir($credentialsDir) === true)
            {
                Filesystem::deleteDir($credentialsDir);
            }
        };

        register_shutdown_function($deleteCredentials);

        foreach ($config->getSites() as $site)
        {
            $site->getDnsProvider()->writeCredentialsFile($credentialsDir);
        }

        $waiting = $config->getSites()->toArray();
        $running = [];
        $failed = [];

        while (count($waiting) > 0 || count($running) > 0)
        {
            while (count($waiting) > 0 && count($running) < $config->getMaxParallel())
            {
                $site = array_shift($waiting);
                $running[] = $this->startCertbot($config, $site, $accountId, $credentialsDir);
            }

            $this->waitForOutput(...$running);
            $stillRunning = [];

            foreach ($running as $certbot)
            {
                $certbot->poll();

                if ($certbot->hasFinished() === false)
                {
                    $stillRunning[] = $certbot;
                }
                elseif ($certbot->hasSucceeded() === true && $this->tryCopyCertificateFiles($certbot->getSite()))
                {
                    # Done with this site.
                }
                else
                {
                    $this->reportFailure($certbot);
                    $failed[] = $certbot->getSite();
                }
            }

            $running = $stillRunning;
        }

        $deleteCredentials();
        return new SiteCollection(...$failed);
    }


    /**
     * Register the Let's Encrypt account all the sites share, unless there already is one, from an earlier run (or
     * from versions before 2.0.0, which kept it in the same place).
     *
     * @return string - the account's ID, which certbot is given, so it's never left to choose between several.
     *
     * @throws CertbotFailedException - if it couldn't be registered.
     */
    private function registerAccountIfNeeded(Config $config): string
    {
        $accountIds = $this->listAccountIds();

        if (count($accountIds) === 0)
        {
            print "Registering a Let's Encrypt account for {$config->getEmail()}" . PHP_EOL;

            $command = [
                $this->m_certbotPath,
                "register",
                "--non-interactive",
                "--agree-tos",
                "--no-eff-email",
                "--email",
                $config->getEmail(),
                ...$this->getFolderArguments($this->m_letsEncryptDir, "account"),
            ];

            $output = [];
            $quotedCommand = implode(" ", array_map("escapeshellarg", $command));
            exec($quotedCommand . " 2>&1", $output, $exitCode);
            print implode(PHP_EOL, $output) . PHP_EOL;
            $accountIds = $this->listAccountIds();

            if ($exitCode !== 0 || count($accountIds) === 0)
            {
                $help = "see certbot's output above";
                throw new CertbotFailedException("Couldn't register a Let's Encrypt account ({$help}).");
            }
        }

        if (count($accountIds) > 1)
        {
            print "There are several Let's Encrypt accounts, so every site uses the first, {$accountIds[0]}." . PHP_EOL;
        }

        return $accountIds[0];
    }


    /**
     * @return list<string> - the IDs of the Let's Encrypt accounts in the Let's Encrypt folder, sorted.
     */
    private function listAccountIds(): array
    {
        $accountsDir = "{$this->m_letsEncryptDir}/" . self::ACCOUNTS_SUBFOLDER;
        $ids = [];

        if (is_dir($accountsDir) === true)
        {
            foreach (scandir($accountsDir) as $name)
            {
                if ($name !== "." && $name !== ".." && is_dir("{$accountsDir}/{$name}") === true)
                {
                    $ids[] = $name;
                }
            }
        }

        sort($ids);
        return $ids;
    }


    /**
     * Start certbot for a site, in its own folder, with a fresh copy of the shared account.
     */
    private function startCertbot(Config $config, Site $site, string $accountId, string $credentialsDir): RunningCertbot
    {
        $siteDir = "{$this->m_letsEncryptDir}/sites/{$site->getCertName()}";
        $siteAccountsDir = "{$siteDir}/accounts";

        if (is_dir($siteAccountsDir) === true)
        {
            Filesystem::deleteDir($siteAccountsDir);
        }

        Filesystem::mkdir($siteDir, "0700", true, true);
        Filesystem::copyDir("{$this->m_letsEncryptDir}/accounts", $siteAccountsDir);
        $provider = $site->getDnsProvider();

        $command = [
            $this->m_certbotPath,
            "certonly",
            "--non-interactive",
            "--agree-tos",
            "--no-eff-email",
            "--email",
            $config->getEmail(),
            "--account",
            $accountId,
            ...$this->getFolderArguments($siteDir, $site->getCertName()),
            "--cert-name",
            $site->getCertName(),
            "--keep-until-expiring",
            "--domains",
            implode(",", $site->getDomains()),
            ...$config->getKeyType()->getCertbotArguments(),
            ...$provider->getCertbotArguments($credentialsDir),
        ];

        $environment = array_merge(getenv(), $provider->getCertbotEnvironment());
        print "[{$site->getDestFolder()}] Starting certbot for " . implode(", ", $site->getDomains()) . PHP_EOL;
        return new RunningCertbot($site, $command, $environment);
    }


    /**
     * Get certbot's arguments for where it keeps its files: $configDir for its account and certificates, and folders
     * of their own, named $name, for its working files and logs.
     * @return list<string>
     */
    private function getFolderArguments(string $configDir, string $name): array
    {
        return [
            "--config-dir",
            $configDir,
            "--work-dir",
            "{$this->m_letsEncryptDir}/work/{$name}",
            "--logs-dir",
            "{$this->m_letsEncryptDir}/logs/{$name}",
        ];
    }


    /**
     * Wait up to a second for any of them to have output (or finish), so polling doesn't use the CPU while they wait.
     */
    private function waitForOutput(RunningCertbot ...$running): void
    {
        $streams = [];

        foreach ($running as $certbot)
        {
            $streams[] = $certbot->getOutputStream();
        }

        $write = null;
        $except = null;

        if (count($streams) > 0)
        {
            stream_select($streams, $write, $except, 1);
        }
    }


    private function reportFailure(RunningCertbot $certbot): void
    {
        $folder = $certbot->getSite()->getDestFolder();
        print "[{$folder}] Certbot failed, so its files in the output folder were left as they were." . PHP_EOL;

        if ($certbot->hitRateLimit() === true)
        {
            $help = "It hit a Let's Encrypt rate limit, so try again after the time it gives above";
            print "[{$folder}] {$help}." . PHP_EOL;
        }
    }


    /**
     * Copy a site's certificate files into the output folder, reporting it if that fails, rather than stopping while
     * other sites are still being fetched.
     * @return bool - whether they were copied.
     */
    private function tryCopyCertificateFiles(Site $site): bool
    {
        try
        {
            $this->copyCertificateFiles($site);
            $copied = true;
        }
        catch (\Exception $e)
        {
            print "[{$site->getDestFolder()}] Couldn't copy the certificate: {$e->getMessage()}" . PHP_EOL;
            $copied = false;
        }

        return $copied;
    }


    /**
     * Copy a site's certificate files from certbot's folder into the output folder, following certbot's links to the
     * real files, readable only by the output owner.
     *
     * @throws CertbotFailedException - if certbot succeeded, but a file isn't there.
     * @throws \RuntimeException - if a file couldn't be copied, or its permissions couldn't be set.
     * @throws FilesystemException - if a folder couldn't be made, or given to the owner.
     */
    private function copyCertificateFiles(Site $site): void
    {
        $from = "{$this->m_letsEncryptDir}/sites/{$site->getCertName()}/live/{$site->getCertName()}";
        $to = "{$this->m_outputDir}/{$site->getDestFolder()}";
        Filesystem::mkdir($to, "0755", true);
        self::setOwnerAndMode($to, $this->m_outputOwner, 0700);
        print "[{$site->getDestFolder()}] Copying the certificate to {$to}" . PHP_EOL;

        foreach (self::CERTIFICATE_FILES as $filename)
        {
            $source = realpath("{$from}/{$filename}");

            if ($source === false)
            {
                throw new CertbotFailedException("Certbot succeeded, but there's no {$from}/{$filename}.");
            }

            $destination = "{$to}/{$filename}";
            $previousUmask = umask(0077);
            $copied = copy($source, $destination);
            umask($previousUmask);

            if ($copied === false)
            {
                throw new \RuntimeException("Couldn't copy {$source} to {$destination}.");
            }

            self::setOwnerAndMode($destination, $this->m_outputOwner, 0600);
        }
    }


    /**
     * @throws \RuntimeException - if the mode couldn't be set.
     */
    private static function setOwnerAndMode(string $path, string $owner, int $mode): void
    {
        Filesystem::chown($path, $owner);
        Filesystem::chgrp($path, $owner);

        if (chmod($path, $mode) === false)
        {
            throw new \RuntimeException("Couldn't set the permissions of {$path}.");
        }
    }
}

<?php

namespace Programster\CertbotWrapper;

/**
 * One certbot process, running for one site, whose output is printed as it arrives, each line labelled with the
 * site, so the output of several at once can be told apart. It changes as the process runs, so isn't readonly.
 */
final class RunningCertbot
{
    private readonly Site $m_site;

    /** @var resource */
    private $m_process;

    /** @var resource */
    private $m_output;

    private string $m_partialLine = "";
    private bool $m_hitRateLimit = false;
    private bool $m_hasFinished = false;
    private int $m_exitCode = -1;


    /**
     * Start certbot for a site.
     *
     * @param Site $site - the site it's for, which labels its output.
     *
     * @param list<string> $command - certbot's path, followed by its arguments.
     *
     * @param array<string, string> $environment - the environment variables it's run with.
     *
     * @throws \RuntimeException - if it couldn't be started.
     */
    public function __construct(Site $site, array $command, array $environment)
    {
        # stdin is empty, so certbot can never wait for an answer, and stderr goes to the same place as stdout, so
        # the two stay in order.
        $descriptors = [0 => ["file", "/dev/null", "r"], 1 => ["pipe", "w"], 2 => ["redirect", 1]];
        $process = proc_open($command, $descriptors, $pipes, null, $environment);

        if ($process === false)
        {
            throw new \RuntimeException("Couldn't start certbot for {$site->getDestFolder()}.");
        }

        stream_set_blocking($pipes[1], false);
        $this->m_site = $site;
        $this->m_process = $process;
        $this->m_output = $pipes[1];
    }


    /**
     * Print any output that has arrived, and check whether it has finished, in which case its exit code is kept.
     */
    public function poll(): void
    {
        if ($this->m_hasFinished === false)
        {
            $this->readOutput();
            $status = proc_get_status($this->m_process);

            # The exit code is only given the first time the process is seen to have stopped, so it's kept now.
            if ($status["running"] === false)
            {
                stream_set_blocking($this->m_output, true);
                $this->readOutput();
                $this->printLine($this->m_partialLine, false);
                fclose($this->m_output);
                proc_close($this->m_process);
                $this->m_exitCode = $status["exitcode"];
                $this->m_hasFinished = true;
            }
        }
    }


    private function readOutput(): void
    {
        $chunk = stream_get_contents($this->m_output);
        $text = $this->m_partialLine . (($chunk === false) ? "" : $chunk);
        $lines = explode("\n", $text);
        $this->m_partialLine = array_pop($lines);

        foreach ($lines as $line)
        {
            $this->printLine($line, true);
        }
    }


    private function printLine(string $line, bool $printIfEmpty): void
    {
        if (str_contains($line, "rateLimited") === true)
        {
            $this->m_hitRateLimit = true;
        }

        if ($printIfEmpty === true || $line !== "")
        {
            print "[{$this->m_site->getDestFolder()}] {$line}" . PHP_EOL;
        }
    }


    # Accessors
    public function getSite(): Site { return $this->m_site; }
    public function hasFinished(): bool { return $this->m_hasFinished; }
    public function hasSucceeded(): bool { return $this->m_hasFinished === true && $this->m_exitCode === 0; }
    public function hitRateLimit(): bool { return $this->m_hitRateLimit; }

    /** @return resource */
    public function getOutputStream() { return $this->m_output; }
}

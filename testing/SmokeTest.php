<?php

namespace Programster\CertbotWrapper\Testing;

/**
 * A small test runner. Each test is a named callback, which fails if it throws (including a failed assert()) or
 * raises any warning, notice or deprecation.
 */
final class SmokeTest
{
    private int $m_numPassed = 0;

    /** @var list<string> */
    private array $m_failures = [];

    /** @var list<string> */
    private array $m_warnings = [];


    public function __construct()
    {
        error_reporting(-1);

        $recordWarning = function (int $number, string $message, string $file, int $line): bool {
            $this->m_warnings[] = "[E{$number}] {$message} @ " . basename($file) . ":{$line}";
            return true;
        };

        set_error_handler($recordWarning);
    }


    /**
     * Run one test, recording it as failed if it throws, or raises any warnings.
     */
    public function run(string $label, callable $test): void
    {
        $numWarningsBefore = count($this->m_warnings);
        $error = "";

        try
        {
            $test();
        }
        catch (\Throwable $e)
        {
            $error = get_class($e) . ": " . $e->getMessage() . " @ " . basename($e->getFile()) . ":" . $e->getLine();
        }

        $newWarnings = array_slice($this->m_warnings, $numWarningsBefore);

        if ($error !== "")
        {
            $this->m_failures[] = "{$label}: {$error}";
        }
        elseif (count($newWarnings) > 0)
        {
            $this->m_failures[] = "{$label}: " . implode("; ", $newWarnings);
        }
        else
        {
            $this->m_numPassed++;
        }
    }


    /**
     * Check that $code throws an exception of $class whose message contains $messagePart.
     */
    public static function assertThrows(callable $code, string $class, string $messagePart): void
    {
        $thrown = null;

        try
        {
            $code();
        }
        catch (\Throwable $e)
        {
            $thrown = $e;
        }

        $description = ($thrown === null) ? "nothing" : get_class($thrown) . ": " . $thrown->getMessage();
        assert($thrown instanceof $class, "Expected {$class}, but got {$description}");
        assert(str_contains($thrown->getMessage(), $messagePart), "Expected \"{$messagePart}\" in: {$description}");
    }


    # Accessors
    public function getNumPassed(): int { return $this->m_numPassed; }

    /** @return list<string> */
    public function getFailures(): array { return $this->m_failures; }
}

<?php

/*
 * Checks the README and config.yaml.example list every key type and DNS provider type there is, so they can't fall
 * behind the enums, which are where they're defined.
 */

use Programster\CertbotWrapper\Enums\DnsProviderTypeEnum;
use Programster\CertbotWrapper\Enums\KeyTypeEnum;
use Programster\CertbotWrapper\Testing\SmokeTest;

/** @var SmokeTest $smoke */

$listsEveryValue = function (): void {
    $docs = [
        "README.md" => file_get_contents("/home/admin/README.md"),
        "config.yaml.example" => file_get_contents("/home/admin/config.yaml.example"),
    ];

    $cases = array_merge(KeyTypeEnum::cases(), DnsProviderTypeEnum::cases());

    foreach ($docs as $docName => $text)
    {
        foreach ($cases as $case)
        {
            assert(str_contains($text, $case->value), "{$docName} doesn't mention {$case->value}");
        }
    }
};

$smoke->run("Docs: list every key type and DNS provider type", $listsEveryValue);

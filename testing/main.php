<?php

/*
 * Runs the tests in testing/tests/, inside the image (see run-tests.sh), and reports any that fail, throw, or raise a
 * warning. Exits with 0 if everything passed, or 1 if anything failed.
 */

require_once('/home/admin/src/vendor/autoload.php');
require_once(__DIR__ . '/SmokeTest.php');

use Programster\CertbotWrapper\Testing\SmokeTest;

# The tests check things with assert(), which does nothing unless zend.assertions is 1, so every test would pass.
if (ini_get('zend.assertions') !== '1')
{
    echo "zend.assertions must be 1 for the tests to check anything. Run: php -d zend.assertions=1 " . __FILE__ . "\n";
    exit(1);
}

$smoke = new SmokeTest();
$testFiles = glob(__DIR__ . '/tests/*Test.php');
sort($testFiles);

foreach ($testFiles as $testFile)
{
    require $testFile;
}

$failures = $smoke->getFailures();
printf("PHP %s: %d passed, %d failed\n", PHP_VERSION, $smoke->getNumPassed(), count($failures));

foreach ($failures as $failure)
{
    echo "  FAIL {$failure}\n";
}

exit(count($failures) === 0 ? 0 : 1);

<?php

namespace Programster\CertbotWrapper\Exceptions;

/**
 * The YAML config, or an environment variable it names, has a mistake in it. The message says what, and where.
 */
final class InvalidConfigException extends \Exception
{
}

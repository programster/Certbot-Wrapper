<?php

namespace Programster\CertbotWrapper\Exceptions;

/**
 * Certbot failed at something every certificate depends on (e.g. registering the Let's Encrypt account), or its
 * files weren't where they should be, so nothing more can be done.
 */
final class CertbotFailedException extends \Exception
{
}

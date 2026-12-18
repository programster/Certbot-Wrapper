<?php

namespace Programster\CertbotWrapper\Enums;

/**
 * The type and size of private key each certificate is given, set by keyType in the YAML config.
 * Let's Encrypt only accepts these: ECDSA on the P-256 or P-384 curve, or RSA of 2048, 3072 or 4096 bits.
 */
enum KeyTypeEnum: string
{
    case ECDSA_256 = "ecdsa-256";
    case ECDSA_384 = "ecdsa-384";
    case RSA_2048 = "rsa-2048";
    case RSA_3072 = "rsa-3072";
    case RSA_4096 = "rsa-4096";


    /**
     * Get the certbot arguments that ask for this type of key.
     * @return list<string>
     */
    public function getCertbotArguments(): array
    {
        return match ($this) {
            self::ECDSA_256 => ["--key-type", "ecdsa", "--elliptic-curve", "secp256r1"],
            self::ECDSA_384 => ["--key-type", "ecdsa", "--elliptic-curve", "secp384r1"],
            self::RSA_2048 => ["--key-type", "rsa", "--rsa-key-size", "2048"],
            self::RSA_3072 => ["--key-type", "rsa", "--rsa-key-size", "3072"],
            self::RSA_4096 => ["--key-type", "rsa", "--rsa-key-size", "4096"],
        };
    }
}

<?php

namespace App\Tests\Fixtures;

/**
 * The keys are not part of the repository, because secret scanners report them.
 */
class EncryptionKeys {

    private static string $otherSecretKey;

    public static function create(): void {
        $other = sodium_crypto_box_keypair();
        self::$otherSecretKey = base64_encode(sodium_crypto_box_secretkey($other));

        $_ENV['SELF_KEYPAIR'] = $_SERVER['SELF_KEYPAIR'] = base64_encode(sodium_crypto_box_keypair());
        $_ENV['OTHER_PUBLICKEY'] = $_SERVER['OTHER_PUBLICKEY'] = base64_encode(sodium_crypto_box_publickey($other));
    }

    public static function getOtherSecretKey(): string {
        return self::$otherSecretKey;
    }
}

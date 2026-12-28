<?php

namespace App\UI;

readonly class IbanUtils {

    public function __construct() {

    }

    /**
     * The check of the IBAN ignores spaces of any kind, so they must not get into the stored IBAN either. Spaces other
     * than the usual one come in when an IBAN is copied from a document.
     */
    public static function normalize(string $iban): string {
        return mb_strtoupper(preg_replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $iban) ?? $iban);
    }

    public function disguiseIban(string|null $iban): string|null {
        if(empty($iban)) {
            return null;
        }

        for($idx = 0; $idx < strlen($iban) - 4; $idx++) {
            $iban[$idx] = '*';
        }

        return $iban;
    }
}

<?php

namespace App\Tests\Fixtures;

use phpseclib3\Crypt\RSA;
use phpseclib3\File\X509;

/**
 * The files are not part of the repository, because secret scanners report private keys. phpseclib is used because PHP's
 * own OpenSSL functions depend on a configuration file, which is often missing on Windows.
 */
class SamlKeys {

    private const string DIRECTORY = __DIR__ . '/saml';

    /**
     * Existing files are replaced, so that no test runs with outdated ones.
     */
    public static function create(): void {
        self::createKeyPair('sp');
        $certificate = self::createKeyPair('idp');

        file_put_contents(self::DIRECTORY . '/idp.xml', <<<XML
            <?xml version="1.0"?>
            <EntityDescriptor xmlns="urn:oasis:names:tc:SAML:2.0:metadata" entityID="https://idp.example.com/">
                <IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">
                    <KeyDescriptor use="signing">
                        <KeyInfo xmlns="http://www.w3.org/2000/09/xmldsig#">
                            <X509Data>
                                <X509Certificate>$certificate</X509Certificate>
                            </X509Data>
                        </KeyInfo>
                    </KeyDescriptor>
                    <SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://idp.example.com/idp/saml"/>
                    <SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" Location="https://idp.example.com/idp/saml"/>
                </IDPSSODescriptor>
            </EntityDescriptor>
            XML);
    }

    /**
     * @return string Certificate without header and footer, as needed for the metadata
     */
    private static function createKeyPair(string $name): string {
        // the default padding results in a certificate which is not signed the way certificates of the single sign-on are
        $key = RSA::createKey(2048)->withPadding(RSA::SIGNATURE_PKCS1);

        $subject = new X509();
        $subject->setPublicKey($key->getPublicKey());
        $subject->setDNProp('id-at-commonName', sprintf('%s.example.com', $name));

        $issuer = new X509();
        $issuer->setPrivateKey($key);
        $issuer->setDN($subject->getDN());

        $x509 = new X509();
        $x509->setEndDate('+100 years');
        $certificate = $x509->saveX509($x509->sign($issuer, $subject));

        file_put_contents(sprintf('%s/%s.key', self::DIRECTORY, $name), $key->toString('PKCS8'));
        file_put_contents(sprintf('%s/%s.crt', self::DIRECTORY, $name), $certificate);

        return preg_replace('/-----[^-]+-----|\s+/', '', $certificate);
    }
}

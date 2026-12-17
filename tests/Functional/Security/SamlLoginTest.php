<?php

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Tests\Functional\FunctionalTestCase;
use DateTime;
use DOMDocument;
use LightSaml\ClaimTypes;
use LightSaml\Credential\KeyHelper;
use LightSaml\Credential\X509Certificate;
use LightSaml\Helper;
use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Assertion\Attribute;
use LightSaml\Model\Assertion\AttributeStatement;
use LightSaml\Model\Assertion\AudienceRestriction;
use LightSaml\Model\Assertion\AuthnContext;
use LightSaml\Model\Assertion\AuthnStatement;
use LightSaml\Model\Assertion\Conditions;
use LightSaml\Model\Assertion\EncryptedAssertionWriter;
use LightSaml\Model\Assertion\Issuer;
use LightSaml\Model\Assertion\NameID;
use LightSaml\Model\Assertion\Subject;
use LightSaml\Model\Assertion\SubjectConfirmation;
use LightSaml\Model\Assertion\SubjectConfirmationData;
use LightSaml\Model\Context\SerializationContext;
use LightSaml\Model\Protocol\Response;
use LightSaml\Model\Protocol\Status;
use LightSaml\Model\Protocol\StatusCode;
use LightSaml\Model\XmlDSig\SignatureWriter;
use LightSaml\SamlConstants;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SchulIT\CommonBundle\Saml\ClaimTypes as SamlClaimTypes;

/**
 * The identity provider is simulated with its own key pair. It signs and encrypts the way the single sign-on does.
 */
class SamlLoginTest extends FunctionalTestCase {

    private const string IDP_ENTITY_ID = 'https://idp.example.com/';
    private const string USER_ID = '7f3b1c52-8f0e-4b53-9d0c-5f5f0f2f6a11';
    private const string CERTIFICATES = __DIR__ . '/../../Fixtures/saml';

    public function testAnonymousUserIsSentToIdentityProvider(): void {
        $this->client->request('GET', '/orders');
        self::assertResponseRedirects('http://localhost/saml/login?idp=https://idp.example.com/');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[method="post"][action="https://idp.example.com/idp/saml"] input[name="SAMLRequest"]');
    }

    public function testLoginCreatesUserAndOpensRequestedPage(): void {
        $this->sendResponse($this->createEncryptedResponse($this->requestLogin(), 'idp'));
        self::assertResponseRedirects('http://localhost/orders');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $user = $this->findUser();
        $this->assertNotNull($user);
        $this->assertSame('neu@example.com', $user->getUsername());
        $this->assertSame([ 'ROLE_USER' ], $user->getRoles());
        $this->assertSame('90001', $user->getAssociatedStudents()->first()->getExternalId());
    }

    public function testLoginWithSha256Signature(): void {
        $this->sendResponse($this->createEncryptedResponse($this->requestLogin(), 'idp', XMLSecurityKey::RSA_SHA256));
        self::assertResponseRedirects('http://localhost/orders');
    }

    public function testResponseSignedWithUnknownKeyIsRejected(): void {
        $this->sendResponse($this->createEncryptedResponse($this->requestLogin(), 'sp'));
        $this->assertLoginWasRejected();
    }

    public function testUnsignedResponseIsRejected(): void {
        $requestId = $this->requestLogin();
        $response = $this->createResponse($requestId);
        $response->addAssertion($this->createAssertion($requestId));

        $this->sendResponse($this->toXml($response));
        $this->assertLoginWasRejected();
    }

    public function testModifiedResponseIsRejected(): void {
        $requestId = $this->requestLogin();
        $assertion = $this->createAssertion($requestId);
        $assertion->setSignature($this->createSignature('idp'));

        $response = $this->createResponse($requestId);
        $response->addAssertion($assertion);
        $response->setSignature($this->createSignature('idp'));

        $this->sendResponse(str_replace('neu@example.com', 'admin@example.com', $this->toXml($response)));
        $this->assertLoginWasRejected();
    }

    public function testResponseForAnotherServiceIsRejected(): void {
        $this->sendResponse($this->createEncryptedResponse($this->requestLogin(), 'idp', audience: 'https://other.example.com/'));
        $this->assertLoginWasRejected();
    }

    private function assertLoginWasRejected(): void {
        $this->assertFalse($this->client->getResponse()->isRedirect('http://localhost/orders'));
        $this->assertNull($this->findUser());

        $this->client->request('GET', '/orders');
        self::assertResponseRedirects('http://localhost/saml/login?idp=https://idp.example.com/');
    }

    private function findUser(): User|null {
        return $this->em()->getRepository(User::class)->findOneBy([ 'idpIdentifier' => self::USER_ID ]);
    }

    /**
     * @return string ID of the request the response must refer to
     */
    private function requestLogin(): string {
        $this->client->request('GET', '/orders');
        $request = $this->client->followRedirect()->filter('input[name="SAMLRequest"]')->attr('value');

        $document = new DOMDocument();
        $document->loadXML(base64_decode($request));

        return $document->documentElement->getAttribute('ID');
    }

    private function sendResponse(string $xml): void {
        $this->client->request('POST', '/saml/login_check', [ 'SAMLResponse' => base64_encode($xml) ]);
    }

    private function createEncryptedResponse(string $requestId, string $signer, string $algorithm = XMLSecurityKey::RSA_SHA1, string|null $audience = null): string {
        $assertion = $this->createAssertion($requestId, $audience);
        $assertion->setSignature($this->createSignature($signer, $algorithm));

        $encryptedAssertion = new EncryptedAssertionWriter(XMLSecurityKey::AES128_CBC, XMLSecurityKey::RSA_OAEP_MGF1P);
        $encryptedAssertion->encrypt($assertion, KeyHelper::createPublicKey(X509Certificate::fromFile(self::CERTIFICATES . '/sp.crt')));

        $response = $this->createResponse($requestId);
        $response->addEncryptedAssertion($encryptedAssertion);
        $response->setSignature($this->createSignature($signer, $algorithm));

        return $this->toXml($response);
    }

    private function createSignature(string $signer, string $algorithm = XMLSecurityKey::RSA_SHA1): SignatureWriter {
        return new SignatureWriter(
            X509Certificate::fromFile(sprintf('%s/%s.crt', self::CERTIFICATES, $signer)),
            KeyHelper::createPrivateKey(sprintf('%s/%s.key', self::CERTIFICATES, $signer), '', true, $algorithm)
        );
    }

    private function toXml(Response $response): string {
        $context = new SerializationContext();
        $response->serialize($context->getDocument(), $context);

        return $context->getDocument()->saveXML();
    }

    private function createResponse(string $requestId): Response {
        $response = new Response();
        $response
            ->setStatus(new Status(new StatusCode(SamlConstants::STATUS_SUCCESS)))
            ->setInResponseTo($requestId)
            ->setId(Helper::generateID())
            ->setIssueInstant(new DateTime())
            ->setDestination('http://localhost/saml/login_check')
            ->setIssuer(new Issuer(self::IDP_ENTITY_ID));

        return $response;
    }

    private function createAssertion(string $requestId, string|null $audience = null): Assertion {
        $attributes = new AttributeStatement();

        foreach([
            SamlClaimTypes::ID => self::USER_ID,
            SamlClaimTypes::EXTERNAL_ID => '90001',
            SamlClaimTypes::SERVICES => '{"url":"https://example.com/","name":"Test","description":"Test","icon":"fa-solid fa-bus"}',
            ClaimTypes::COMMON_NAME => 'neu@example.com',
            ClaimTypes::GIVEN_NAME => 'Nele',
            ClaimTypes::SURNAME => 'Neu',
            ClaimTypes::EMAIL_ADDRESS => 'neu@example.com',
            'urn:roles' => 'ROLE_USER'
        ] as $name => $value) {
            $attributes->addAttribute(new Attribute($name, $value));
        }

        return new Assertion()
            ->setId(Helper::generateID())
            ->setIssueInstant(new DateTime())
            ->setIssuer(new Issuer(self::IDP_ENTITY_ID))
            ->setSubject(
                new Subject()
                    ->setNameID(new NameID('neu@example.com', SamlConstants::NAME_ID_FORMAT_UNSPECIFIED))
                    ->addSubjectConfirmation(
                        new SubjectConfirmation()
                            ->setMethod(SamlConstants::CONFIRMATION_METHOD_BEARER)
                            ->setSubjectConfirmationData(
                                new SubjectConfirmationData()
                                    ->setInResponseTo($requestId)
                                    ->setNotOnOrAfter(new DateTime('+1 minute'))
                                    ->setRecipient('http://localhost/saml/login_check')
                            )
                    )
            )
            ->setConditions(
                new Conditions()
                    ->setNotBefore(new DateTime('-1 minute'))
                    ->setNotOnOrAfter(new DateTime('+1 minute'))
                    ->addItem(new AudienceRestriction([ $audience ?? $_ENV['SAML_ENTITY_ID'] ]))
            )
            ->addItem($attributes)
            ->addItem(
                new AuthnStatement()
                    ->setAuthnInstant(new DateTime())
                    ->setSessionIndex('session')
                    ->setAuthnContext(new AuthnContext()->setAuthnContextClassRef(SamlConstants::AUTHN_CONTEXT_PASSWORD_PROTECTED_TRANSPORT))
            );
    }
}

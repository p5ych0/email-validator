<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use LogicException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Email;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\InvalidAddress;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';
    private const string ORIGINAL = 'Jane.Doe+promo@GoogleMail.com';

    public function testOfflineParsingPreservesSubmittedAddressAndStoresNoSecret(): void
    {
        $service = new EmailValidator(
            ['fingerprint_key' => self::KEY, 'blocked_domains' => ['googlemail.com']],
            new MailDomainChecker(static fn () => self::fail('Local parsing must never query DNS.')),
        );
        $email = $service->parse(self::ORIGINAL);

        self::assertSame(self::ORIGINAL, $email->original());
        self::assertSame(self::ORIGINAL, (string) $email);
        self::assertSame(json_encode(self::ORIGINAL), json_encode($email, JSON_THROW_ON_ERROR));
        self::assertSame('janedoe@gmail.com', $email->canonical());
        self::assertSame('c262e6a69656c785042642a12b70b77d', $email->fingerprint());
        self::assertSame($service->fingerprint($email->canonical()), $email->fingerprint());
        self::assertNotSame($service->fingerprint($email->canonical(), str_repeat('x', 32)), $email->fingerprint());
        self::assertStringNotContainsString(self::KEY, serialize($email));
        self::assertNull($service->check(self::ORIGINAL)->email());
        self::assertNull($service->check('bad')->email());
    }

    public function testSuccessfulChecksPreserveIdnAndUseConfiguredDigest(): void
    {
        $service = new EmailValidator([
            'fingerprint_key' => self::KEY,
            'fingerprint_format' => 'base64url',
            'fingerprint_length' => 22,
        ]);
        $original = 'Jane.Doe+news@bücher.de';
        $result = $service->check($original, ['spoof', 'tld']);
        $email = $result->email();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($original, $email->original());
        self::assertSame('jane.doe+news@xn--bcher-kva.de', $email->canonical());
        self::assertSame($result->canonical(), $email->canonical());
        self::assertSame($service->fingerprint($email->canonical()), $email->fingerprint());
        self::assertSame(22, strlen($email->fingerprint()));
        self::assertNull($result->catchAllStatus());
    }

    public function testFingerprintsAreOptionalAndNeverUseAnImplicitKey(): void
    {
        $email = (new EmailValidator())->parse(self::ORIGINAL);
        self::assertSame(self::ORIGINAL, $email->original());
        $this->expectException(LogicException::class);
        $email->fingerprint();
    }

    public function testRelaxedValidationCannotBypassFingerprintProtection(): void
    {
        $service = new EmailValidator(['fingerprint_key' => self::KEY]);
        $result = $service->check('person@xn--gmil-63d.com', ['syntax']);
        self::assertTrue($result->isValid());
        $this->expectException(LogicException::class);
        $result->email()->fingerprint();
    }

    public function testAConfiguredKeyCannotBeTooShort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EmailValidator(['fingerprint_key' => str_repeat('x', 31)]);
    }

    public function testInvalidMailboxesCannotBeParsed(): void
    {
        $this->expectException(InvalidAddress::class);
        (new EmailValidator())->parse('bad');
    }
}

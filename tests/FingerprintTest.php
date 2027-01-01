<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\EmailValidationException;
use PHPUnit\Framework\TestCase;

final class FingerprintTest extends TestCase
{
    private const string ADDRESS = 'janedoe@gmail.com';
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function testDefaultIs32LowercaseHexCharactersWithoutNetworkAccess(): void
    {
        $validator = new EmailValidator([], new MailDomainChecker(static function () {
            self::fail('Fingerprinting must not query DNS.');
        }));
        $canonical = $validator->canonicalize('Jane.Doe+promo@googlemail.com');
        self::assertSame(self::ADDRESS, $canonical);
        $digest = $validator->fingerprint(email: $canonical, key: self::KEY);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $digest);
        self::assertSame('c262e6a69656c785042642a12b70b77d', $digest);
        self::assertSame($digest, $validator->fingerprint($validator->canonicalize('JANE.DOE@gmail.com'), self::KEY));
        self::assertNotSame($digest, $validator->fingerprint($canonical, random_bytes(32)));
    }

    public function testLengthAndFormatCanBeConfiguredIndependently(): void
    {
        $full = new EmailValidator(['fingerprint_length' => 64]);
        self::assertSame(
            'c262e6a69656c785042642a12b70b77d94ffd58564094172a7985c262e21b90d',
            $full->fingerprint(self::ADDRESS, self::KEY),
        );

        $url = new EmailValidator(['fingerprint_format' => 'base64url']);
        self::assertSame('wmLmppZWx4UEJkKhK3C3fZT_1YVkCUFy', $url->fingerprint(self::ADDRESS, self::KEY));
        $short = new EmailValidator(['fingerprint_format' => 'Base64URL', 'fingerprint_length' => 22]);
        self::assertSame('wmLmppZWx4UEJkKhK3C3fQ', $short->fingerprint(self::ADDRESS, self::KEY));
    }

    public function testBothEncodingsRoundTripEachSupportedByteLength(): void
    {
        $raw = hash_hmac('sha256', self::ADDRESS, self::KEY, true);
        foreach (range(16, 32) as $bytes) {
            $expected = substr($raw, 0, $bytes);
            $hex = new EmailValidator(['fingerprint_format' => 'HEX', 'fingerprint_length' => $bytes * 2]);
            self::assertSame(bin2hex($expected), $hex->fingerprint(self::ADDRESS, self::KEY));

            $length = strlen(rtrim(base64_encode($expected), '='));
            $url = new EmailValidator(['fingerprint_format' => 'base64url', 'fingerprint_length' => $length]);
            $encoded = $url->fingerprint(self::ADDRESS, self::KEY);
            self::assertSame($length, strlen($encoded));
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $encoded);
            self::assertSame($expected, base64_decode(strtr($encoded, '-_', '+/'), true));
            self::assertSame(rtrim(strtr(base64_encode($expected), '+/', '-_'), '='), $encoded);
        }
    }

    public function testInvalidSettingsFailWhenConstructingTheValidator(): void
    {
        foreach (['md5', 'binary', '', null, 0, []] as $format) {
            self::assertInvalidSetting(['fingerprint_format' => $format], 'fingerprint_format');
        }
        foreach ([-2, 0, 30, 31, 33, 63, 65, 66, 32.5, false, null, '32foo', []] as $length) {
            self::assertInvalidSetting(['fingerprint_length' => $length], 'fingerprint_length');
        }
        foreach ([0, 20, 21, 25, 29, 33, 37, 41, 44, 64] as $length) {
            self::assertInvalidSetting([
                'fingerprint_format' => 'base64url',
                'fingerprint_length' => $length,
            ], 'fingerprint_length');
        }
    }

    private static function assertInvalidSetting(array $config, string $setting): void
    {
        try {
            new EmailValidator($config);
            self::fail('Accepted an invalid ' . $setting);
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($setting, $e->getMessage());
        }
    }

    public function testFingerprintRejectsNonCanonicalInputWithoutDisclosingTheAddress(): void
    {
        $validator = new EmailValidator(['domain_rules' => ['company.org' => ['strip_plus']]]);
        $key = random_bytes(32);
        foreach ([
            'JaneDoe@gmail.com', 'jane.doe@gmail.com', 'janedoe+tag@gmail.com', 'janedoe@googlemail.com',
            'User@EXAMPLE.ORG', 'info@bücher.de', 'alice+promo@company.org', 'a_b-c.d@proton.me',
        ] as $address) {
            try {
                $validator->fingerprint($address, $key);
                self::fail('Fingerprint accepted a non-canonical address.');
            } catch (InvalidArgumentException $error) {
                self::assertStringNotContainsString($address, $error->getMessage());
            }
        }
    }

    public function testProviderModeFingerprintPreservesCanonicalCaseAndIdnEncoding(): void
    {
        $validator = new EmailValidator(['local_part_case' => 'provider']);
        $key = random_bytes(32);
        $canonical = $validator->canonicalize('Jane.Doe+news@bücher.de');
        self::assertSame('Jane.Doe+news@xn--bcher-kva.de', $canonical);
        self::assertSame(substr(hash_hmac('sha256', $canonical, $key), 0, 32), $validator->fingerprint($canonical, $key));
        self::assertNotSame(
            $validator->fingerprint('A@example.org', $key),
            $validator->fingerprint('a@example.org', $key)
        );
    }

    public function testFingerprintRejectsMalformedAddresses(): void
    {
        $this->expectException(EmailValidationException::class);
        (new EmailValidator())->fingerprint('not-an-email', random_bytes(32));
    }

    public function testFingerprintRequiresAKeyOfAtLeast32Bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EmailValidator())->fingerprint('janedoe@gmail.com', random_bytes(31));
    }
}

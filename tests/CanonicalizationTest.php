<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\DomainName;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\EmailValidationException;
use P5ych0\EmailValidator\Exception\InvalidDomain;
use PHPUnit\Framework\TestCase;

final class CanonicalizationTest extends TestCase
{
    public function testOfflineCanonicalizationIsIdempotent(): void
    {
        $validator = new EmailValidator([], new MailDomainChecker(static function () {
            self::fail('Canonicalization must not use DNS.');
        }));
        $examples = [
            'Jane.Doe+news+more@GMAIL.COM' => 'janedoe@gmail.com',
            'J.A.N.E.D.O.E@GoogleMail.com' => 'janedoe@gmail.com',
            'X+tag@gmail.com' => 'x@gmail.com',
            'Jane.Doe+news@EXAMPLE.ORG' => 'jane.doe+news@example.org',
            'Jane.Doe+news@sub.gmail.com' => 'jane.doe+news@sub.gmail.com',
            'Jane.Doe+news@gmail.com.example.org' => 'jane.doe+news@gmail.com.example.org',
            'a+b+c@proton.me' => 'a@proton.me',
            'a.b+news@protonmail.com' => 'ab@protonmail.com',
            'A_b-C.d+news@proton.me' => 'abcd@proton.me',
            'A_b-C.d+пошта@pm.me' => 'abcd@pm.me',
            'info@ΟΣ.GR' => 'info@xn--0xai.gr',
            'a+b+tag@proton.me.example.net' => 'a+b+tag@proton.me.example.net',
            '+help@example.org' => '+help@example.org',
            "o'brian+1@EXAMPLE.NET" => "o'brian+1@example.net",
            'корабель@Пошта.ua' => 'корабель@xn--80a1acn3a.ua',
            'info@bücher.de' => 'info@xn--bcher-kva.de',
            "info@bu\u{0308}cher.de" => 'info@xn--bcher-kva.de',
            'info@faß.de' => 'info@xn--fa-hia.de',
            'user@mailinator.com' => 'user@mailinator.com',
        ];
        foreach ($examples as $original => $expected) {
            self::assertSame($expected, $validator->canonicalize($original), $original);
            self::assertSame($expected, $validator->canonicalize($expected), $expected);
        }
    }

    public function testAsciiLowercasingCombinesKeysThatProviderModeKeepsSeparate(): void
    {
        $config = ['fingerprint_key' => str_repeat('k', 32)];
        $provider = new EmailValidator(['local_part_case' => 'provider'] + $config);
        $upper = 'Jane@example.org';
        $lower = 'jane@example.org';
        self::assertSame($upper, $provider->canonicalize($upper));
        self::assertNotSame($provider->parse($upper)->fingerprint(), $provider->parse($lower)->fingerprint());

        $validator = new EmailValidator(['local_part_case' => 'ascii'] + $config);
        $email = $validator->parse($upper);
        self::assertSame($upper, $email->original());
        self::assertSame($lower, $email->canonical());
        self::assertSame($validator->fingerprint($lower), $email->fingerprint());
        self::assertSame($email->fingerprint(), $validator->check($lower, ['syntax'])->email()->fingerprint());

        $this->expectException(InvalidArgumentException::class);
        $validator->fingerprint($upper);
    }

    public function testAsciiLowercasingPreservesDomainRulesAndDoesNotAddUnicodeMappings(): void
    {
        $validator = new EmailValidator([
            'local_part_case' => 'ascii',
            'domain_rules' => ['icloud.com' => [], 'example.net' => ['lowercase']],
        ]);
        foreach ([
            'J.A-B_C+Tag@EXAMPLE.ORG' => 'j.a-b_c+tag@example.org',
            'J.A+Tag@bücher.de' => 'j.a+tag@xn--bcher-kva.de',
            'J.A+Tag@hey.com' => 'j.a@hey.com',
            'J.A+Tag@runbox.com' => 'j.a@runbox.com',
            'J.A+Tag@icloud.com' => 'j.a+tag@icloud.com',
            'J.A+Tag@googlemail.com' => 'ja@gmail.com',
            'J.A-B_C+Tag@pm.me' => 'jabc@pm.me',
            'Jane-Shop@yahoo.com' => 'jane-shop@yahoo.com',
            'MÜLLER@example.org' => 'mÜller@example.org',
            'Пошта@example.org' => 'Пошта@example.org',
            'Пошта@example.net' => 'пошта@example.net',
        ] as $input => $expected) {
            self::assertSame($expected, $validator->canonicalize($input), $input);
            self::assertSame($expected, $validator->canonicalize($expected), $expected);
        }
    }

    public function testAsciiLowercasingRequiresABoolean(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EmailValidator(['lowercase_ascii_local_part' => 'false']);
    }

    public function testDomainSpecificSettingsApplyOnlyToAnExactMatch(): void
    {
        $validator = new EmailValidator([
            'local_part_case' => 'provider',
            'domain_rules' => [
                'EXAMPLE.org' => ['strip_plus', 'lowercase'],
                'пошта.ua' => ['ignore_dots'],
            ],
        ]);
        self::assertSame('j.d@example.org', $validator->canonicalize('J.D+promo@example.ORG'));
        self::assertSame('J.D+promo@sub.example.org', $validator->canonicalize('J.D+promo@sub.example.org'));
        self::assertSame('JD+promo@xn--80a1acn3a.ua', $validator->canonicalize('J.D+promo@пошта.ua'));
        self::assertSame('janedoe@gmail.com', $validator->canonicalize('Jane.Doe@gmail.com'));
    }

    public function testUnicodeDnsNamesUseNonTransitionalCaseMapping(): void
    {
        self::assertSame('xn--i-9bb.com', DomainName::ascii('İ.com'));
        self::assertNotSame(DomainName::ascii('faß.de'), DomainName::ascii('fass.de'));
    }

    public function testMailboxLimitsCountBytesAfterDomainConversion(): void
    {
        $validator = new EmailValidator();
        // The ASCII domain is 189 bytes, including the IDNA label.
        $domain = str_repeat('abc.', 42) . 'mail.bücher.de';
        self::assertSame(189, strlen(DomainName::ascii($domain)));
        foreach ([str_repeat('a', 64), str_repeat('я', 32)] as $local) {
            $address = $local . '@' . $domain;
            self::assertSame(254, strlen($validator->canonicalize($address)));
            self::assertFalse($validator->isValid($local . '1@example.org', ['syntax']));
            self::assertFalse($validator->isValid($local . '@a' . $domain, ['syntax']));
        }

        $longDomain = str_repeat(str_repeat('a', 63) . '.', 3) . str_repeat('b', 61);
        self::assertSame(253, strlen(DomainName::ascii($longDomain)));
        self::assertFalse($validator->isValid('x@' . $longDomain, ['syntax']));
        self::assertTrue($validator->isValid('x@' . substr($longDomain, 1), ['syntax']));
        $this->expectException(InvalidDomain::class);
        DomainName::ascii($longDomain . 'c');
    }

    public function testProviderModePreservesUtf8AtomsWithoutComposingOrStrippingMarks(): void
    {
        $validator = new EmailValidator([
            'local_part_case' => 'provider',
            'domain_rules' => ['example.net' => ['lowercase']],
        ]);
        foreach (["e\u{0301}", 'é', 'नमस्ते', 'مُحَمَّد', '📫'] as $local) {
            $address = $local . '@example.org';
            self::assertSame($address, $validator->canonicalize($address));
        }
        self::assertSame("i\u{0307}sim@example.net", $validator->canonicalize('İsim@example.net'));
    }

    public function testRegistrationExcludesQuotedAndInvisibleLocalPartsEvenInSyntaxOnlyMode(): void
    {
        $validator = new EmailValidator();
        foreach ([
            '"a b"', '"user"', '"a@b"', "a\u{034F}b", "a\u{FE0F}", "a\u{2028}b", "a\xFF", "a\nb",
            "\u{2800}", "a\u{2800}b", "\u{0301}", "a.\u{0301}", "\u{3164}",
        ] as $local) {
            self::assertFalse($validator->isValid($local . '@example.org', ['syntax']));
        }
    }

    public function testBadRulesFailOnConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EmailValidator(['domain_rules' => ['example.org' => ['strip_pluz']]]);
    }

    public function testMalformedAddressesNeverBecomeValidByRemovingCharacters(): void
    {
        $validator = new EmailValidator();
        foreach ([
            '', 'a', '@example.com', 'john@', 'a@b@c.net', 'user@localhost', 'user@192.0.2.1',
            'a@foo.123', 'user@[127.0.0.1]', 'a@-example.com', 'a@xn--.com', 'a@example.com.',
            'a@foo..com', 'a@foo_bar.org', 'a@foo bar.org', 'a@' . str_repeat('a', 64) . '.com',
            ' a@example.com', "a@example.com\n", "a\0b@example.org", "a@\xFF.net",
            "a@exa\u{200B}mple.com", "a\u{200B}b@example.org", "a@exam\u{00AD}ple.org",
            '"user+tag"@example.org', 'first..last@gmail.com', '.first@gmail.com', 'first.@gmail.com',
            'first.+x@gmail.com', '+suffix@gmail.com', 'user_name@gmail.com', 'test@ｇｍａｉｌ.com',
            str_repeat('a', 65) . '@example.org', str_repeat('ю', 33) . '@example.org',
            str_repeat('a', 64) . '@' . str_repeat('abc.', 47) . 'de',
        ] as $invalid) {
            try {
                $validator->canonicalize($invalid);
                self::fail('Accepted invalid address ' . bin2hex($invalid));
            } catch (EmailValidationException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}

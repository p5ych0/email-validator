<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\DomainName;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\EmailValidationException;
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
            'Jane.Doe+news@EXAMPLE.ORG' => 'Jane.Doe+news@example.org',
            'Jane.Doe+news@sub.gmail.com' => 'Jane.Doe+news@sub.gmail.com',
            'Jane.Doe+news@gmail.com.example.org' => 'Jane.Doe+news@gmail.com.example.org',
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

    public function testDomainSpecificSettingsApplyOnlyToAnExactMatch(): void
    {
        $validator = new EmailValidator([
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

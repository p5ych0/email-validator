<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;

final class EmailValidatorTest extends TestCase
{
    public function testLocalFailuresShortCircuitDnsAndDoNotExposeAnIdentity(): void
    {
        $validator = new EmailValidator(['protected_domains' => ['apple.com']], new MailDomainChecker(static function () {
            self::fail('Unexpected DNS lookup.');
        }));

        foreach ([
            'bad input' => ValidationResult::INVALID_ADDRESS,
            'me@-example.net' => ValidationResult::INVALID_DOMAIN,
            'john@maiLINATOR.com' => ValidationResult::DISPOSABLE,
            'користувач@mailinator.com' => ValidationResult::DISPOSABLE,
            'somebody@news.mailinator.com' => ValidationResult::DISPOSABLE,
            "j\u{043e}hn@example.com" => ValidationResult::SUSPICIOUS,
            "me@gm\u{0430}il.com" => ValidationResult::SUSPICIOUS,
            'me@xn--gmil-63d.com' => ValidationResult::SUSPICIOUS,
            'me@xn--80ak6aa92e.com' => ValidationResult::SUSPICIOUS,
            'me@gmai1.com' => ValidationResult::SUSPICIOUS,
            'me@www.gmai1.com' => ValidationResult::SUSPICIOUS,
        ] as $input => $error) {
            $result = $validator->check($input);
            self::assertFalse($result->isValid(), $input);
            self::assertSame($error, $result->reason(), $input);
            self::assertNull($result->canonical());
            self::assertFalse($result->isRetryable());
        }
    }

    public function testDnsUsesOriginalRoutingDomainAndNeverDeterminesIdentityRules(): void
    {
        $queries = [];
        $validator = new EmailValidator([], new MailDomainChecker(static function ($host, $type) use (&$queries) {
            $queries[] = [$host, $type];
            return $type === DNS_MX
                ? [['target' => 'aspmx.l.google.com', 'pri' => 10]]
                : [['ip' => '192.0.2.5']];
        }));
        $result = $validator->check('Name.Test+tag@EXAMPLE.ORG');
        self::assertTrue($result->isValid());
        self::assertNull($result->reason());
        self::assertSame('name.test+tag@example.org', $result->canonical());
        self::assertSame('nametest@gmail.com', $validator->check('Name.Test+tag@googlemail.com')->canonical());
        self::assertSame([
            ['example.org', DNS_MX], ['aspmx.l.google.com', DNS_A],
            ['googlemail.com', DNS_MX], ['aspmx.l.google.com', DNS_A],
        ], $queries);
    }

    public function testMixedLatinAndCyrillicLabelsAreRejectedBeforeDnsInEitherNotation(): void
    {
        $validator = new EmailValidator([], new MailDomainChecker(static function () {
            self::fail('Mixed-script domains must fail before DNS.');
        }));
        foreach ([
            "gma\u{0456}\u{0406}.com", 'xn--gma-lhda.com',
            "\u{043E}utlo\u{043E}k.com", 'xn--utlok-iyee.com',
            "www.\u{0440}r\u{043E}t\u{043E}n.me", 'www.xn--rtn-sedbi.me',
            "u\u{043A}r.net", 'xn--ur-2lc.net',
            "п\u{006F}шта.укр", 'xn--o-8sb7bn3a.xn--j1amh',
            "m\u{0430}il.example.org",
        ] as $domain) {
            $result = $validator->check('jane@' . $domain);
            self::assertSame(ValidationResult::SUSPICIOUS, $result->reason(), $domain);
            self::assertNull($result->email());
            self::assertNull($result->canonical());
        }
    }

    public function testScriptsMayDifferBetweenDomainLabelsAndTheLocalPart(): void
    {
        $validator = new EmailValidator(['check_dns' => false]);
        foreach (['пошта.укр', 'пошта.com', 'пошта.example.org', 'mail.пошта.укр', 'gmail.com', 'outlook.com'] as $domain) {
            self::assertTrue($validator->isValid('jane@' . $domain), $domain);
        }
        self::assertTrue($validator->isValid('Іван@example.org'));
    }

    public function testAsciiLookalikesAreCheckedOnlyAgainstProtectedDomainSuffixes(): void
    {
        $validator = new EmailValidator(['protected_domains' => ['login.example.org']], new MailDomainChecker(static function () {
            self::fail('A suspicious domain must fail before DNS.');
        }));
        foreach (['gmaiI.com', 'gmaii.com', 'www.GMAII.COM', '0utlook.com', 'outl00k.com', 'news.l0gin.example.org'] as $domain) {
            $address = 'jane@' . $domain;
            self::assertSame(ValidationResult::SUSPICIOUS, $validator->check($address)->reason(), $domain);
            self::assertSame(strtolower($address), $validator->check($address, ['syntax'])->canonical());
        }
        foreach (['GMAIL.COM', 'Outlook.com', 'login.example.org', '0utlook.com.example.org', 'mygmaii.com', 'example0.net'] as $domain) {
            self::assertTrue($validator->isValid('jane@' . $domain, ['spoof']), $domain);
        }
    }

    public function testExtraProtectedDomainsCannotBlockTheOriginalOrExemptItsLookalike(): void
    {
        $validator = new EmailValidator([
            'check_dns' => false,
            'protected_domains' => ['gmaii.com', 'login.gmail.com'],
        ]);
        self::assertTrue($validator->isValid('jane@gmail.com'));
        self::assertTrue($validator->isValid('jane@login.gmail.com'));
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check('jane@gmaii.com')->reason());
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check('jane@l0gin.gmail.com')->reason());
    }

    public function testPlusSeparatesScriptsWithoutChangingProviderAliasRules(): void
    {
        $validator = new EmailValidator(['check_dns' => false, 'fingerprint_key' => str_repeat('k', 32)]);
        foreach ([
            'jane+тест@ukr.net' => 'jane+тест@ukr.net',
            'Jane+Тест@ukr.net' => 'jane+тест@ukr.net',
            'Іван+News+Тест@example.org' => 'іван+news+тест@example.org',
            'Jane+Тест@outlook.com' => 'jane@outlook.com',
        ] as $original => $key) {
            $result = $validator->check($original);
            self::assertTrue($result->isValid(), $original);
            self::assertSame($original, $result->email()->original());
            self::assertSame($key, $result->canonical());
            self::assertSame($validator->fingerprint($key), $result->email()->fingerprint());
        }
        self::assertNotSame($validator->parse('jane@ukr.net')->fingerprint(), $validator->parse('jane+тест@ukr.net')->fingerprint());
    }

    public function testPlusDoesNotHideSpoofingWithinSegmentsOrOtherIcuWarnings(): void
    {
        $validator = new EmailValidator(['check_dns' => false]);
        foreach ([
            "j\u{0430}ne+тест", "jane+t\u{0435}st", "jane+тест+t\u{0435}st",
            'jane.тест', 'jane1+١', "jane+тест\u{0301}\u{0301}",
        ] as $local) {
            self::assertSame(ValidationResult::SUSPICIOUS, $validator->check($local . '@ukr.net')->reason(), $local);
        }
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check('jane1+١@gmail.com')->reason());
    }

    public function testExplicitlyDisabledDnsDoesNotDisableLocalChecks(): void
    {
        $validator = new EmailValidator([
            'check_dns' => false,
            'blocked_domains' => ['blocked.org'],
            'allowed_domains' => ['support.mailinator.com'],
        ], new MailDomainChecker(static function () {
            self::fail('DNS should be disabled.');
        }));
        self::assertTrue($validator->isValid('help@support.mailinator.com'));
        self::assertFalse($validator->isValid('help@blocked.org'));
        self::assertFalse($validator->isValid('help@mailinator.com'));
        self::assertFalse($validator->isValid('help@xn--gmil-63d.com'));
        self::assertTrue($validator->isValid('help@пошта.ua'));
    }

    public function testDnsFailureIsNotReportedAsAMissingDomain(): void
    {
        foreach ([
            ValidationResult::DNS_TEMPORARY => false,
            ValidationResult::NO_MAIL => [],
            ValidationResult::NULL_MX => [['target' => '.', 'pri' => 0]],
        ] as $expected => $records) {
            $validator = new EmailValidator([], new MailDomainChecker(static fn () => $records));
            $result = $validator->check('test@example.net');
            self::assertFalse($result->isValid());
            self::assertSame($expected, $result->reason());
            self::assertSame($expected === ValidationResult::DNS_TEMPORARY, $result->isRetryable());
        }
    }
}

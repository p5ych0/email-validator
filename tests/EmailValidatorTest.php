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

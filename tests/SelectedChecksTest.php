<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\Check;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\SuspiciousAddress;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;

final class SelectedChecksTest extends TestCase
{
    private const string LOOKALIKE = 'person@xn--gmil-63d.com';
    private const array ALL_ENABLED = [
        'check_smtp' => true,
        'check_smtp_recipient' => true,
        'smtp_ehlo_domain' => 'sender.example.org',
    ];

    public function testExplicitListsSelectOnlyTheNamedLocalChecks(): void
    {
        $validator = self::withoutNetwork();
        foreach ([
            ['name@company.invalid', Check::Tld, ValidationResult::UNKNOWN_TLD],
            [self::LOOKALIKE, Check::Spoof, ValidationResult::SUSPICIOUS],
            ['user@mailinator.com', Check::Disposable, ValidationResult::DISPOSABLE],
        ] as [$email, $check, $reason]) {
            $others = array_values(array_diff(['tld', 'spoof', 'disposable'], [$check->value]));
            self::assertTrue($validator->isValid($email, checks: $others));
            self::assertSame($reason, $validator->check($email, [$check])->reason());
            self::assertSame($reason, $validator->check($email, [$check->value])->reason());
            self::assertTrue($validator->isValid($email, [Check::Syntax]));
            self::assertSame($reason, $validator->check($email)->reason());
        }
    }

    public function testSyntaxAndProviderRulesAlwaysApply(): void
    {
        $validator = self::withoutNetwork();
        foreach ([[], ['syntax'], [Check::Tld], ['dns']] as $checks) {
            foreach (['bad', 'a@bad_domain.com', 'a@localhost', "a\r\n@gmail.com", 'a..b@gmail.com', '+x@gmail.com'] as $bad) {
                self::assertFalse($validator->isValid($bad, $checks));
            }
        }
        $result = $validator->check('Jane.Doe+signup@GoogleMail.com', []);
        self::assertSame('janedoe@gmail.com', $result->canonical());
        self::assertNull($result->recipientStatus());
    }

    public function testLocalDefaultsCanBeDisabledWithoutChangingStrictFingerprints(): void
    {
        $validator = self::withoutNetwork([
            'check_tld' => false, 'check_spoof' => false, 'check_disposable' => false, 'check_dns' => false,
        ]);
        foreach (['a@example.invalid' => 'tld', 'a@mailinator.com' => 'disposable', self::LOOKALIKE => 'spoof'] as $email => $check) {
            self::assertTrue($validator->isValid($email));
            self::assertFalse($validator->isValid($email, [$check]));
            self::assertTrue($validator->isValid($email, null));
        }

        $this->expectException(SuspiciousAddress::class);
        $validator->fingerprint(self::LOOKALIKE, str_repeat('x', 32));
    }

    public function testOrderAndDuplicatesDoNotCauseExtraWork(): void
    {
        $validator = self::withoutNetwork(self::ALL_ENABLED);
        $checks = [Check::SmtpRecipient, 'dns', 'smtp', 'disposable', 'disposable', 'tld'];
        self::assertSame(ValidationResult::DISPOSABLE, $validator->check('a@mailinator.com', $checks)->reason());
        self::assertSame(ValidationResult::UNKNOWN_TLD, $validator->check('a@org.invalid', $checks)->reason());
    }

    public function testNetworkDependenciesOnlyRunInTheRequiredDirection(): void
    {
        $lookups = $connections = 0;
        $dns = new MailDomainChecker(static function ($host, $type) use (&$lookups) {
            ++$lookups;
            return $type === DNS_A ? [['ip' => '1.1.1.1']] : [];
        });
        $transport = new SmtpProbe(static function () use (&$connections) {
            ++$connections;
            return false;
        });
        $validator = new EmailValidator(self::ALL_ENABLED, $dns, $transport);
        $email = 'person@example.org';

        self::assertTrue($validator->isValid($email, ['tld', 'spoof', 'disposable']));
        self::assertSame([0, 0], [$lookups, $connections]);

        $dnsOnly = $validator->check($email, [Check::Dns, 'dns']);
        self::assertTrue($dnsOnly->isValid());
        self::assertNull($dnsOnly->recipientStatus());
        self::assertSame([2, 0], [$lookups, $connections]);

        $greeting = $validator->check($email, [Check::Smtp]);
        self::assertSame(ValidationResult::SMTP_UNAVAILABLE, $greeting->reason());
        self::assertNull($greeting->recipientStatus());
        self::assertSame([5, 1], [$lookups, $connections]);

        foreach ([[Check::SmtpRecipient], null, ['smtp_recipient', 'smtp', 'dns']] as $checks) {
            $result = $validator->check($email, $checks);
            self::assertTrue($result->isValid());
            self::assertSame('unknown', $result->recipientStatus());
        }
        self::assertSame([14, 4], [$lookups, $connections]);
    }

    public function testInvalidOrDisabledSelectionsFailBeforeDns(): void
    {
        foreach ([
            [[], ['spoof', 'typo'], 'Unknown email check'],
            [[], [''], 'Unknown email check'],
            [[], ['dns' => true], 'list'],
            [[], [null], 'Unknown email check'],
            [['check_dns' => false], ['dns'], 'check_dns'],
            [['check_dns' => false] + self::ALL_ENABLED, ['smtp_recipient'], 'check_dns'],
            [[], ['smtp'], 'check_smtp'],
            [[], ['smtp_recipient'], 'check_smtp'],
            [['check_smtp_recipient' => false] + self::ALL_ENABLED, ['smtp_recipient'], 'check_smtp_recipient'],
        ] as [$config, $checks, $message]) {
            try {
                self::withoutNetwork($config)->check('person@example.org', $checks);
                self::fail('Invalid checks should not be silently ignored.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private static function withoutNetwork(array $config = []): EmailValidator
    {
        return new EmailValidator(
            $config,
            new MailDomainChecker(static fn () => self::fail('Unexpected DNS lookup.')),
            new SmtpProbe(static fn () => self::fail('Unexpected SMTP connection.')),
        );
    }
}

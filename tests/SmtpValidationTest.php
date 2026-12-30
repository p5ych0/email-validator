<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;

final class SmtpValidationTest extends TestCase
{
    private const array ENABLED = [
        'check_smtp' => true,
        'smtp_ehlo_domain' => 'Mail.Example.org',
        'smtp_timeout_ms' => 1000,
    ];

    public function testOnlyExplicitOptInWithDnsCanReachTheTransport(): void
    {
        $smtp = self::unreachable();
        $dns = self::implicitMx('1.1.1.1');
        foreach ([[], ['check_smtp' => false], ['check_smtp' => 'true'], ['check_smtp' => 'false'], ['check_smtp' => 1]] as $config) {
            self::assertTrue((new EmailValidator($config, $dns, $smtp))->isValid('jane@gmail.com'));
        }

        $noDns = new MailDomainChecker(static fn () => self::fail('Unexpected DNS query.'));
        $offline = new EmailValidator(['check_dns' => false, 'check_smtp' => true], $noDns, $smtp);
        self::assertTrue($offline->isValid('jane@gmail.com'));

        $validator = new EmailValidator(self::ENABLED, $noDns, $smtp);
        self::assertSame('jane@gmail.com', $validator->canonicalize('J.A.N.E+promo@gmail.com'));
        self::assertSame(32, strlen($validator->fingerprint('jane@gmail.com', str_repeat('k', 32))));
        foreach (['no-at', 'x@y.invalid', 'a@mailinator.com', 'user@gmаil.com'] as $address) {
            self::assertFalse($validator->isValid($address));
        }
    }

    public function testDnsRejectionsNeverConnect(): void
    {
        foreach ([
            [false, ValidationResult::DNS_TEMPORARY],
            [[], ValidationResult::NO_MAIL],
            [[['target' => '.', 'pri' => 0]], ValidationResult::NULL_MX],
        ] as [$records, $reason]) {
            $dns = new MailDomainChecker(static fn () => $records);
            $validator = new EmailValidator(self::ENABLED, $dns, self::unreachable());
            self::assertSame($reason, $validator->check('a@example.org')->reason());
        }
    }

    public function testProbeUsesTheOriginalRouteInMxOrderAndSendsNoMailbox(): void
    {
        $queries = $attempts = [];
        $dns = new MailDomainChecker(static function ($host, $type) use (&$queries) {
            $queries[] = [$host, $type];

            return match ([$host, $type]) {
                ['googlemail.com', DNS_MX] => [
                    ['target' => 'second.example.org', 'pri' => 20],
                    ['target' => 'first.example.org', 'pri' => 10],
                    ['target' => 'unused.example.org', 'pri' => 30],
                ],
                ['first.example.org', DNS_A] => [['ip' => '127.0.0.1'], ['ip' => '1.1.1.1']],
                ['first.example.org', DNS_AAAA] => [],
                ['second.example.org', DNS_A] => [['ip' => '1.1.1.1'], ['ip' => '8.8.8.8']],
                default => self::fail('Unexpected query after a successful connection.'),
            };
        });
        $probe = new SmtpProbe(static function ($endpoint, $timeout) use (&$attempts, &$peer) {
            $attempts[] = $endpoint;
            self::assertGreaterThan(0, $timeout);
            self::assertLessThanOrEqual(1, $timeout);
            if (count($attempts) === 1) {
                return false;
            }

            [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            fwrite($peer, "220 mail.example.org ready\r\n250 hello\r\n");

            return $client;
        });

        $result = (new EmailValidator(self::ENABLED, $dns, $probe))->check('Jane.Doe+promo@googlemail.com');
        self::assertSame('janedoe@gmail.com', $result->canonical());
        self::assertSame("EHLO mail.example.org\r\nQUIT\r\n", stream_get_contents($peer));
        fclose($peer);
        self::assertSame(['tcp://1.1.1.1:25', 'tcp://8.8.8.8:25'], $attempts);
        self::assertCount(4, $queries);
    }

    public function testOnlyPrivateRoutesAreRejectedAndResolverErrorsStayRetryable(): void
    {
        $dns = self::implicitMx('10.0.0.1', '169.254.169.254', '192.168.0.9');
        $result = (new EmailValidator(self::ENABLED, $dns, self::unreachable()))->check('a@example.org');
        self::assertSame(ValidationResult::SMTP_NO_PUBLIC_ROUTE, $result->reason());
        self::assertFalse($result->isRetryable());

        $dns = new MailDomainChecker(static fn ($name, $type) => match ($type) {
            DNS_MX => [],
            DNS_A => [['ip' => '127.0.0.1']],
            DNS_AAAA => false,
        });
        $result = (new EmailValidator(self::ENABLED, $dns, self::unreachable()))->check('a@example.org');
        self::assertSame(ValidationResult::DNS_TEMPORARY, $result->reason());
        self::assertTrue($result->isRetryable());
    }

    public function testAttemptsAreBoundedPerCheckAndInconclusiveSmtpIsRetryable(): void
    {
        $dns = self::implicitMx('1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4');
        $attempts = [];
        $probe = new SmtpProbe(static function ($endpoint) use (&$attempts) {
            $attempts[] = $endpoint;

            return false;
        });
        $validator = new EmailValidator(self::ENABLED, $dns, $probe);
        foreach ([3, 6] as $count) {
            $result = $validator->check('a@example.org');
            self::assertSame(ValidationResult::SMTP_UNAVAILABLE, $result->reason());
            self::assertTrue($result->isRetryable());
            self::assertNull($result->canonical());
            self::assertCount($count, $attempts);
        }
    }

    public function testEnabledSmtpRequiresSafeClientIdentityAndBoundedTimeout(): void
    {
        foreach ([
            ['smtp_ehlo_domain' => null], ['smtp_ehlo_domain' => 'localhost'],
            ['smtp_ehlo_domain' => "mx.example.org\r\nQUIT"], ['smtp_timeout_ms' => 99],
            ['smtp_timeout_ms' => 10001],
        ] as $bad) {
            try {
                new EmailValidator($bad + self::ENABLED);
                self::fail('Expected invalid SMTP settings to be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString(array_key_first($bad), $e->getMessage());
            }
        }
    }

    private static function implicitMx(string ...$ips): MailDomainChecker
    {
        return new MailDomainChecker(static fn ($host, $type) => $type === DNS_A
            ? array_map(static fn ($ip) => ['ip' => $ip], $ips)
            : []);
    }

    private static function unreachable(): SmtpProbe
    {
        return new SmtpProbe(static fn () => self::fail('Unexpected SMTP connection.'));
    }
}

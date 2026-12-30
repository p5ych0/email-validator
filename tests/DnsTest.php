<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Dns\MailDomainChecker;
use PHPUnit\Framework\TestCase;

final class DnsTest extends TestCase
{
    private const A = [['type' => 'A', 'ip' => '192.0.2.7']];
    private const AAAA = [['type' => 'AAAA', 'ipv6' => '2001:db8::7']];

    public function testItRejectsNonDomainsBeforeLookup(): void
    {
        $checker = new MailDomainChecker(static function () {
            self::fail('Invalid input must stay local.');
        });

        foreach (['', 'user@example.org', 'bad_domain.test', 'bad..test', 'a.test..', 'localhost', '127.0.0.1'] as $value) {
            self::assertSame(MailDomainChecker::INVALID, $checker->check($value));
        }
    }

    public function testItResolvesUniqueExchangersInPreferenceOrder(): void
    {
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, [
                self::mx('second.test', 20),
                self::mx('first.test', 40),
                self::mx('FIRST.test.', 10),
                self::mx('third.test', 30),
            ]],
            ['first.test', DNS_A, false],
            ['first.test', DNS_AAAA, []],
            ['second.test', DNS_A, self::A],
        ]);
    }

    public function testAnMxWithNoAddressCannotFallBackToTheDomain(): void
    {
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [self::mx('mx.test')]],
            ['mx.test', DNS_A, []],
            ['mx.test', DNS_AAAA, []],
        ]);
    }

    public function testAnInvalidTargetDoesNotTriggerAddressLookups(): void
    {
        foreach (['127.0.0.1', 'bad@test.org', 'mx..test', 'localhost'] as $target) {
            $this->assertRouting(MailDomainChecker::INVALID, [
                ['example.org', DNS_MX, [self::mx($target)]],
            ]);
        }
    }

    public function testOnlyAnIsolatedRootMxWithZeroPreferenceMeansNoMail(): void
    {
        foreach (['.', ''] as $root) {
            $this->assertRouting(MailDomainChecker::NULL_MX, [
                ['example.org', DNS_MX, [self::mx($root, 0)]],
            ]);
        }
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [self::mx('mx.test'), self::mx('.', 0)]],
        ]);
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [self::mx('.', 10)]],
        ]);
    }

    public function testImplicitMxAcceptsEitherAddressFamily(): void
    {
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, []],
            ['example.org', DNS_A, self::A],
        ]);
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, []],
            ['example.org', DNS_A, false],
            ['example.org', DNS_AAAA, self::AAAA],
        ]);
    }

    public function testMissingOrMalformedAddressesAreInsufficient(): void
    {
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, []],
            ['example.org', DNS_A, [['ip' => 'bad']]],
            ['example.org', DNS_AAAA, [['ipv6' => '192.0.2.1']]],
        ]);
    }

    public function testDnsFailureDoesNotProveTheDomainIsInvalid(): void
    {
        $this->assertRouting(MailDomainChecker::TEMPORARY, [
            ['example.org', DNS_MX, false],
        ]);
        $this->assertRouting(MailDomainChecker::TEMPORARY, [
            ['example.org', DNS_MX, [self::mx('mx.test')]],
            ['mx.test', DNS_A, []],
            ['mx.test', DNS_AAAA, false],
        ]);
    }

    public function testUncheckedExchangersMakeTheResultInconclusive(): void
    {
        $this->assertRouting(MailDomainChecker::TEMPORARY, [
            ['example.org', DNS_MX, [
                self::mx('one.test', 1),
                self::mx('two.test', 2),
                self::mx('three.test', 3),
                self::mx('four.test', 4),
            ]],
            ['one.test', DNS_A, []],
            ['one.test', DNS_AAAA, []],
            ['two.test', DNS_A, []],
            ['two.test', DNS_AAAA, []],
            ['three.test', DNS_A, []],
            ['three.test', DNS_AAAA, []],
        ]);
    }

    private static function mx(string $target, int $priority = 10): array
    {
        return ['type' => 'MX', 'pri' => $priority, 'target' => $target];
    }

    private function assertRouting(string $expected, array $queries): void
    {
        $checker = new MailDomainChecker(static function (string $host, int $type) use (&$queries) {
            self::assertNotEmpty($queries, 'Unexpected DNS query for ' . $host);
            [$expectedHost, $expectedType, $answer] = array_shift($queries);
            self::assertSame([$expectedHost, $expectedType], [$host, $type]);

            return $answer;
        });

        self::assertSame($expected, $checker->check('Example.ORG'));
        self::assertSame([], $queries);
    }
}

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

    public function testExplicitMxRequiresAnAddressOnTheNamedHost(): void
    {
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [self::mx('mx.test')]],
            ['mx.test', DNS_A, [['host' => 'other.test', 'ip' => '192.0.2.7']]],
            ['mx.test', DNS_AAAA, [['host' => 'other.test', 'ipv6' => '2001:db8::7']]],
        ]);
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, [self::mx('mx.test')]],
            ['mx.test', DNS_A, []],
            ['mx.test', DNS_AAAA, [['host' => 'MX.TEST.', 'ipv6' => '2001:db8::7']]],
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

    public function testAnAliasIsResolvedBeforeConsideringAnImplicitExchanger(): void
    {
        $alias = [['type' => 'CNAME', 'target' => 'Mail.Test.']];
        $this->assertRouting(MailDomainChecker::NULL_MX, [
            ['example.org', DNS_MX, $alias],
            ['mail.test', DNS_MX, [self::mx('.', 0)]],
        ]);
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, $alias],
            ['mail.test', DNS_MX, []],
            ['mail.test', DNS_A, []],
            ['mail.test', DNS_AAAA, self::AAAA],
        ]);
        $this->assertRouting(MailDomainChecker::VALID, [
            ['example.org', DNS_MX, [...$alias, self::mx('mx.test')]],
            ['mx.test', DNS_A, []],
            ['mx.test', DNS_AAAA, self::AAAA],
        ]);
    }

    public function testBrokenAliasesCannotTriggerImplicitDeliveryOrUnboundedLookups(): void
    {
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [['type' => 'CNAME', 'target' => 'bad..test']]],
        ]);
        $this->assertRouting(MailDomainChecker::INVALID, [
            ['example.org', DNS_MX, [['type' => 'CNAME', 'target' => 'alias.test']]],
            ['alias.test', DNS_MX, [['type' => 'CNAME', 'target' => 'EXAMPLE.ORG.']]],
        ]);
        $queries = 0;
        $checker = new MailDomainChecker(static function (string $host, int $type) use (&$queries) {
            self::assertSame(DNS_MX, $type);
            self::assertLessThanOrEqual(9, ++$queries);
            return [['type' => 'CNAME', 'target' => "alias$queries.test"]];
        });
        self::assertSame(MailDomainChecker::TEMPORARY, $checker->check('example.org'));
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

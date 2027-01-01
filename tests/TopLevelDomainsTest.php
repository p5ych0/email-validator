<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;

final class TopLevelDomainsTest extends TestCase
{
    public function testUnknownTldShortCircuitsBlocklistAndDnsEvenWhenDnsIsEnabled(): void
    {
        $validator = new EmailValidator(
            ['blocked_domains' => ['gmail.con', 'mailinator.invalid']],
            new MailDomainChecker(static function () {
                self::fail('Unknown TLD must not reach DNS.');
            })
        );
        foreach (['a@gmail.con', 'a@gmail.com.invalid', 'a@domain.test', 'a@mailinator.invalid'] as $email) {
            $result = $validator->check($email);
            self::assertSame(ValidationResult::UNKNOWN_TLD, $result->reason());
            self::assertNull($result->canonical());
        }
        self::assertSame('a@gmail.con', $validator->canonicalize('a@gmail.con'));
    }

    public function testOnlyTheLastLabelIsUsedAfterIdnaConversion(): void
    {
        $validator = new EmailValidator(['check_dns' => false]);
        self::assertTrue($validator->isValid('a@company.co.uk'));
        self::assertTrue($validator->isValid('a@пошта.укр'));
        self::assertTrue($validator->isValid('a@xn--80a1acn3a.xn--j1amh'));
        self::assertSame('unknown_tld', $validator->check('a@company.unknowninvalid')->reason());
        self::assertTrue($validator->isValid('a@example.COM'));
    }

    public function testUkrainianDomainHasOneAsciiIdentityForTldListsDnsAndFingerprints(): void
    {
        $ascii = 'xn--80a1acn3a.xn--j1amh';
        $queries = [];
        $dns = new MailDomainChecker(static function (string $host, int $type) use (&$queries) {
            $queries[] = [$host, $type];
            return match ($type) {
                DNS_MX => [['target' => 'mx.example.org', 'pri' => 10]],
                DNS_A => [['ip' => '192.0.2.7']],
                default => self::fail('Unexpected DNS request.'),
            };
        });
        $validator = new EmailValidator(['fingerprint_key' => str_repeat('k', 32)], $dns);
        $blocked = new EmailValidator(['blocked_domains' => [$ascii]], $dns);
        foreach (['пошта.укр', 'ПОШТА.УКР', $ascii] as $domain) {
            $input = 'Іван@' . $domain;
            $queries = [];
            self::assertSame(ValidationResult::DISPOSABLE, $blocked->check($input)->reason());
            self::assertSame([], $queries);
            $email = $validator->check($input)->email();
            self::assertSame([[$ascii, DNS_MX], ['mx.example.org', DNS_A]], $queries);
            self::assertSame($input, $email->original());
            self::assertSame('іван@' . $ascii, $email->canonical());
            self::assertSame($validator->fingerprint('іван@' . $ascii), $email->fingerprint());
        }
    }

    public function testExistingTldCannotEstablishAValidMailRoute(): void
    {
        $queries = 0;
        $validator = new EmailValidator([], new MailDomainChecker(static function () use (&$queries) {
            ++$queries;
            return [];
        }));
        self::assertSame(ValidationResult::NO_MAIL, $validator->check('a@missing.example.com')->reason());
        self::assertSame(3, $queries);
    }

    public function testPrivateNamesCanOptOutWithoutChangingIdentity(): void
    {
        $validator = new EmailValidator(['check_tld' => false, 'check_dns' => false]);
        self::assertSame('a@company.test', $validator->check('a@company.test')->canonical());
    }
}

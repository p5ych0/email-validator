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

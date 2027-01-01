<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicMailboxTest extends TestCase
{
    public static function addresses(): iterable
    {
        foreach ([
            'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
            'icloud.com', 'me.com', 'mac.com',
            'fastmail.ca', 'fastmail.cn', 'fastmail.com', 'fastmail.com.au', 'fastmail.fm',
            'fastmail.im', 'fastmail.in', 'fastmail.jp', 'fastmail.mx', 'fastmail.net',
            'fastmail.org', 'fastmail.to', 'fastmail.tw', 'mailbox.org',
        ] as $domain) {
            yield $domain => ['M.I-Le_S+shop+2027@' . strtoupper($domain), 'm.i-le_s@' . $domain];
        }

        foreach (['hey.com', 'runbox.com'] as $domain) {
            yield $domain => ['A.B+shop@' . $domain, 'a.b@' . $domain];
        }

        foreach ([
            'yahoo.com', 'yahoo.co.uk', 'yahoo.fr', 'myyahoo.com', 'ymail.com', 'rocketmail.com',
            'aol.com', 'gmx.de',
        ] as $domain) {
            yield $domain => ['Jo.Smith-shop_one+news@' . $domain, 'jo.smith-shop_one+news@' . $domain];
        }

        foreach (['proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me'] as $domain) {
            yield $domain => ['P.ro-T_on+news+more@' . $domain, 'proton@' . $domain];
        }
    }

    #[DataProvider('addresses')]
    public function testPublicDomainKeysAreStableAndKeepTheOriginal(string $input, string $key): void
    {
        $validator = new EmailValidator(['check_dns' => false, 'fingerprint_key' => str_repeat('k', 32)]);
        $email = $validator->parse($input);
        self::assertSame($input, $email->original());
        self::assertSame($key, $email->canonical());
        self::assertSame($key, $validator->canonicalize($key));
        self::assertSame($validator->fingerprint($key), $email->fingerprint());
        $result = $validator->check($input);
        self::assertSame($key, $result->canonical(), $result->reason() ?? '');
        self::assertSame($input, $result->email()->original());
        self::assertSame($email->fingerprint(), $result->email()->fingerprint());
    }

    public function testAliasRulesNeverApplyByPrefixSuffixOrHostingService(): void
    {
        $validator = new EmailValidator();
        foreach ([
            'outlook.com.example.org', 'sub.hotmail.com', 'yahoo.example.org', 'ymail.example.org',
            'sub.yahoo.com', 'privaterelay.appleid.com', 'sub.icloud.com', 'sub.me.com',
            'name.fastmail.com', 'fastmail.example.org', 'sub.proton.me', 'tuta.com', 'example.org',
        ] as $domain) {
            $address = 'Jo.A-b_c+shop@' . $domain;
            self::assertSame(strtolower($address), $validator->canonicalize($address));
        }
    }

    public function testDifferentMailboxesNeverShareAComparisonKey(): void
    {
        $validator = new EmailValidator();
        $addresses = [
            'jo.smith@outlook.com', 'josmith@outlook.com', 'josmith@hotmail.com',
            'jo@yahoo.com', 'jo-shop@yahoo.com', 'jo-work@yahoo.com', 'jo+shop@yahoo.com',
            'jo@icloud.com', 'jo@me.com', 'jo@mac.com', 'jo@fastmail.com', 'jo@fastmail.fm',
            'jo@proton.me', 'jo@protonmail.com', 'jo@pm.me', 'jo@protonmail.ch',
        ];
        self::assertSame($addresses, array_map($validator->canonicalize(...), $addresses));
    }

    public function testEmptyAndCustomOverridesReplaceOnlyTheSelectedDomain(): void
    {
        $validator = new EmailValidator(['local_part_case' => 'provider', 'domain_rules' => [
            'ICLOUD.COM' => [],
            'outlook.com' => ['lowercase'],
            'fastmail.com' => ['strip_plus'],
        ]]);
        self::assertSame('Jo+shop@icloud.com', $validator->canonicalize('Jo+shop@icloud.com'));
        self::assertSame('jo+shop@outlook.com', $validator->canonicalize('Jo+shop@outlook.com'));
        self::assertSame('Jo@fastmail.com', $validator->canonicalize('Jo+shop@fastmail.com'));
        self::assertSame('jo@fastmail.fm', $validator->canonicalize('Jo+shop@fastmail.fm'));
    }

    public function testTagsCannotHideAnInvalidBaseOrSuspiciousCharacters(): void
    {
        $validator = new EmailValidator(['check_dns' => false]);
        foreach (['+shop@outlook.com', 'jo.+tag@icloud.com', 'a..b+tag@fastmail.fm'] as $input) {
            self::assertSame(ValidationResult::INVALID_ADDRESS, $validator->check($input)->reason());
        }
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check("jo+t\u{0430}g@live.com")->reason());
    }
}

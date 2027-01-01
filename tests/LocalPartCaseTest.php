<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use InvalidArgumentException;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalPartCaseTest extends TestCase
{
    public static function equivalentAddresses(): iterable
    {
        yield 'Ukrainian' => ['Іван@EXAMPLE.ORG', 'іван@example.org'];
        yield 'capital Ukrainian' => ['ІВАН@example.org', 'іван@example.org'];
        yield 'canonical composition' => ["И\u{0306}осип@example.org", 'йосип@example.org'];
        yield 'sharp s' => ['Straße@example.org', 'strasse@example.org'];
        yield 'capital sigma' => ['ΟΣ@example.org', 'οσ@example.org'];
        yield 'final sigma' => ['ος@example.org', 'οσ@example.org'];
        yield 'order marks before folding' => ["Α\u{0345}\u{0301}@example.org", 'άι@example.org'];
        yield 'IDNA only on domain' => ["JOSE\u{0301}@bücher.de", 'josé@xn--bcher-kva.de'];
        yield 'preserve punctuation' => ['J.D-A_B+Tag@example.org', 'j.d-a_b+tag@example.org'];
        yield 'provider lowercase' => ['Straße+Tag@outlook.com', 'strasse@outlook.com'];
        yield 'strip first' => ['Stra-ß_e+Tag@pm.me', 'strasse@pm.me'];
        yield 'tag-only provider' => ['Іван+тег@hey.com', 'іван@hey.com'];
        yield 'keep Yahoo nickname' => ['Straße-Shop@yahoo.com', 'strasse-shop@yahoo.com'];
    }

    #[DataProvider('equivalentAddresses')]
    public function testUnicodeIsTheDefaultAndOnlyChangesTheKey(string $input, string $canonical): void
    {
        foreach ([[], ['local_part_case' => 'unicode']] as $options) {
            $validator = new EmailValidator($options + ['check_dns' => false, 'fingerprint_key' => str_repeat('k', 32)]);
            $email = $validator->check($input)->email();
            self::assertNotNull($email);
            self::assertSame($input, $email->original());
            self::assertSame($input, (string) $email);
            self::assertSame($canonical, $email->canonical());
            self::assertSame($canonical, $validator->canonicalize($canonical));
            self::assertSame($validator->parse($canonical)->fingerprint(), $email->fingerprint());
            self::assertSame($validator->fingerprint($canonical), $email->fingerprint());
        }
    }

    public function testModesRespectProviderAndCustomRules(): void
    {
        foreach ([
            'provider' => ['MÜLLER', 'Straße', 'straße'],
            'ascii' => ['mÜller', 'straße', 'straße'],
            'unicode' => ['müller', 'strasse', 'strasse'],
        ] as $mode => [$plain, $tagged, $lowercase]) {
            $validator = new EmailValidator([
                'local_part_case' => $mode,
                'domain_rules' => ['icloud.com' => [], 'test.org' => ['lowercase', 'strip_plus']],
            ]);
            self::assertSame($plain . '@example.org', $validator->canonicalize('MÜLLER@example.org'));
            self::assertSame($plain . '+1@icloud.com', $validator->canonicalize('MÜLLER+1@icloud.com'));
            self::assertSame($tagged . '@runbox.com', $validator->canonicalize('Straße+1@runbox.com'));
            self::assertSame($lowercase . '@test.org', $validator->canonicalize('Straße+1@test.org'));
            self::assertSame('janedoe@gmail.com', $validator->canonicalize('Jane.Doe+Tag@googlemail.com'));
        }
    }

    public function testLegacyBooleanOnlyAppliesWhenModeIsAbsent(): void
    {
        foreach ([['provider', false], ['ascii', true]] as [$mode, $legacy]) {
            $old = new EmailValidator(['lowercase_ascii_local_part' => $legacy]);
            $new = new EmailValidator(['local_part_case' => $mode]);
            $both = new EmailValidator(['local_part_case' => 'unicode', 'lowercase_ascii_local_part' => $legacy]);
            self::assertSame($new->canonicalize('MÜLLER@example.org'), $old->canonicalize('MÜLLER@example.org'));
            self::assertSame('müller@example.org', $both->canonicalize('MÜLLER@example.org'));
        }
    }

    public function testInvalidModesCannotSilentlyChangeTheLookupPolicy(): void
    {
        foreach (['', 'unknown', 'ASCII', true, false, null, 0, []] as $mode) {
            try {
                new EmailValidator(['local_part_case' => $mode, 'lowercase_ascii_local_part' => true]);
                self::fail('Accepted an unsupported case mode.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('local_part_case', $e->getMessage());
            }
        }
    }

    public function testFoldingCannotHideInvalidInputOrProduceAnInvalidKey(): void
    {
        $validator = new EmailValidator(['check_dns' => false]);
        $base = str_repeat('ᾴ', 16); // 48 bytes before folding, 64 afterwards.
        $domain = str_repeat('abc.', 46) . 'aa.de';
        self::assertSame(254, strlen($validator->canonicalize($base . '@' . $domain)));
        foreach ([
            $base . 'α@example.org', $base . '@a' . $domain, "Jo\u{037E}@example.org",
            str_repeat('ſ', 33) . '@example.org', 'Stra-ß_e.+Tag@pm.me',
        ] as $invalid) {
            $result = $validator->check($invalid, ['syntax']);
            self::assertSame(ValidationResult::INVALID_ADDRESS, $result->reason(), $invalid);
            self::assertNull($result->email());
        }
    }

    public function testSpoofChecksCoverBothTheOriginalAndFoldedKey(): void
    {
        $validator = new EmailValidator(['check_dns' => false, 'fingerprint_key' => str_repeat('k', 32)]);
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check("jo+t\u{0430}g@live.com")->reason());
        self::assertSame(ValidationResult::SUSPICIOUS, $validator->check('aµ@example.org')->reason());
        $relaxed = $validator->check('aµ@example.org', ['syntax']);
        self::assertSame('aμ@example.org', $relaxed->canonical());
        $this->expectException(\LogicException::class);
        $relaxed->email()->fingerprint();
    }

    public function testFingerprintRequiresTheAlreadyFoldedKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EmailValidator())->fingerprint('Іван@example.org', str_repeat('k', 32));
    }
}

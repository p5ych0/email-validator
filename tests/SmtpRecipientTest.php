<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;

final class SmtpRecipientTest extends TestCase
{
    private const array CONFIG = [
        'check_smtp' => true,
        'check_smtp_recipient' => true,
        'smtp_ehlo_domain' => 'sender.example.org',
    ];
    private const string ORIGINAL = 'Jane.Doe+promo@googlemail.com';
    private const string CANONICAL = 'janedoe@gmail.com';
    private const string HELLO = "EHLO sender.example.org\r\n";
    private const string READY = "220 ready\r\n250-mx.example.org\r\n250 STARTTLS\r\n220 go\r\n";
    private const string SECURE = self::HELLO . "STARTTLS\r\n" . self::HELLO;
    private const string REPLIES = self::READY . "250 hello\r\n250 sender accepted\r\n";
    private const string ENVELOPE = self::SECURE . "MAIL FROM:<>\r\nRCPT TO:<" . self::ORIGINAL . ">\r\nQUIT\r\n";

    public function testRecipientCheckRequiresBothExplicitPermissionsAndDns(): void
    {
        $never = new SmtpProbe(static fn () => self::fail('Unexpected SMTP connection.'));
        foreach ([['check_smtp' => false], ['check_smtp' => 'true'], ['check_dns' => false]] as $settings) {
            $result = (new EmailValidator($settings + self::CONFIG, self::dns(), $never))->check(self::ORIGINAL);
            self::assertTrue($result->isValid());
            self::assertNull($result->recipientStatus());
        }

        foreach ([false, 'true', 'false', 1, null] as $flag) {
            $result = $this->dialogue(
                "220 ready\r\n250-mx.example.org\r\n250 STARTTLS\r\n",
                self::HELLO . "QUIT\r\n",
                settings: ['check_smtp_recipient' => $flag],
            );
            self::assertNull($result->recipientStatus());
            self::assertSame(self::CANONICAL, $result->canonical());
        }
    }

    public function testOriginalRecipientAndCanonicalIdentityStaySeparate(): void
    {
        foreach (["250 2.1.5 OK\r\n", "251 Forwarded\r\n"] as $reply) {
            $result = $this->dialogue(self::REPLIES . $reply, self::ENVELOPE);
            self::assertSame('accepted', $result->recipientStatus());
            self::assertTrue($result->isValid());
            self::assertSame(self::CANONICAL, $result->canonical());
        }
    }

    public function testRecipientKeepsOriginalProviderTagAndCase(): void
    {
        $address = 'Jane.Doe+trial@Fastmail.fm';
        $result = $this->dialogue(
            self::REPLIES . "250 OK\r\n",
            str_replace(self::ORIGINAL, $address, self::ENVELOPE),
            $address,
        );
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame('jane.doe@fastmail.fm', $result->canonical());
    }

    public function testAsciiLowercasingNeverChangesTheSmtpRecipient(): void
    {
        $address = 'Jane+Tag@bücher.de';
        $result = $this->dialogue(
            self::REPLIES . "250 OK\r\n",
            str_replace(self::ORIGINAL, 'Jane+Tag@xn--bcher-kva.de', self::ENVELOPE),
            $address,
            settings: ['local_part_case' => 'ascii'],
        );
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame($address, $result->email()->original());
        self::assertSame('jane+tag@xn--bcher-kva.de', $result->canonical());
    }

    public function testOnlyExplicitRecipientFailureBlocksRegistration(): void
    {
        $result = $this->dialogue(self::REPLIES . "550 5.1.1 Bad destination mailbox\r\n", self::ENVELOPE);
        self::assertSame('rejected', $result->recipientStatus());
        self::assertSame(ValidationResult::RECIPIENT_REJECTED, $result->reason());
        self::assertFalse($result->isValid());
        self::assertFalse($result->isRetryable());
        self::assertNull($result->canonical());
    }

    public function testInconclusiveRepliesDoNotBlockOrRepeatTheEnvelope(): void
    {
        foreach ([
            "451 4.7.1 Try later\r\n", "550 Denied\r\n", "550 5.7.1 Policy\r\n", "550 5.1.10 Other status\r\n",
            "550 5.2.1 Disabled\r\n", "550-5.1.1 Invalid\r\n550 5.7.1 Policy\r\n", "550 5.1.1",
            "450 5.1.1 Inconsistent\r\n", "250 5.1.1 Inconsistent\r\n", "252 Unverified\r\n", "malformed\r\n", '',
        ] as $reply) {
            self::assertUnknown($this->dialogue(self::REPLIES . $reply, self::ENVELOPE));
        }

        self::assertUnknown($this->dialogue(
            self::READY . "250 hello\r\n550 5.1.1 Sender refused\r\n",
            self::SECURE . "MAIL FROM:<>\r\nQUIT\r\n",
        ));
    }

    public function testDefaultModeRequiresVerifiedTls(): void
    {
        self::assertUnknown($this->dialogue("220 ready\r\n250 hello\r\n", self::HELLO . "QUIT\r\n"));
        self::assertUnknown($this->dialogue(self::READY, self::HELLO . "STARTTLS\r\n", tls: false));
        self::assertUnknown($this->dialogue(
            "220 ready\r\n250-server\r\n250 STARTTLS\r\n454 unavailable\r\n",
            self::HELLO . "STARTTLS\r\n",
        ));
        self::assertUnknown($this->dialogue(self::READY . "550 5.1.1 Failed\r\n", self::SECURE . "QUIT\r\n"));
    }

    public function testOnlyExplicitOpportunisticModeAllowsAServerWithoutStartTls(): void
    {
        $greeting = "220 ready\r\n250 hello\r\n";
        foreach (['required', 'off', 'optional', '', true, false, null] as $mode) {
            self::assertUnknown($this->dialogue(
                $greeting,
                self::HELLO . "QUIT\r\n",
                settings: ['smtp_tls_mode' => $mode],
            ));
        }

        $settings = ['smtp_tls_mode' => 'opportunistic'];
        $envelope = str_replace(self::SECURE, self::HELLO, self::ENVELOPE);
        foreach (['250 OK' => 'accepted', '451 Later' => 'unknown', '550 5.1.1 Unknown' => 'rejected'] as $reply => $expected) {
            $result = $this->dialogue($greeting . "250 OK\r\n$reply\r\n", $envelope, settings: $settings);
            self::assertSame($expected, $result->recipientStatus());
            self::assertSame($expected !== 'rejected', $result->isValid());
        }
    }

    public function testOpportunisticModeStillUsesAnOfferedUpgradeAndNeverRetriesInCleartext(): void
    {
        $settings = ['smtp_tls_mode' => 'opportunistic'];
        $result = $this->dialogue(self::REPLIES . "250 OK\r\n", self::ENVELOPE, settings: $settings);
        self::assertSame('accepted', $result->recipientStatus());
        foreach ([
            self::READY,
            "220 ready\r\n250-server\r\n250  sTaRtTlS\r\n454 Unavailable\r\n",
            "220 ready\r\n250 STARTTLS\r\n454 Unavailable\r\n",
        ] as $response) {
            self::assertUnknown($this->dialogue(
                $response,
                self::HELLO . "STARTTLS\r\n",
                tls: false,
                settings: $settings,
            ));
        }
        self::assertUnknown($this->dialogue(
            self::READY . "550 Refused\r\n",
            self::SECURE . "QUIT\r\n",
            settings: $settings,
        ));
    }

    public function testOpportunisticModeAloneCannotEnableRecipientChecks(): void
    {
        $result = $this->dialogue(
            "220 ready\r\n250 hello\r\n",
            self::HELLO . "QUIT\r\n",
            settings: ['smtp_tls_mode' => 'opportunistic', 'check_smtp_recipient' => false],
        );
        self::assertTrue($result->isValid());
        self::assertNull($result->recipientStatus());
    }

    public function testUtf8RequiresThePostTlsCapabilityAndIdnUsesAsciiRouting(): void
    {
        $original = 'імя@bücher.de';
        $ready = str_replace('250 STARTTLS', "250-SMTPUTF8\r\n250 STARTTLS", self::READY);
        $result = $this->dialogue($ready . "250 hello\r\n", self::SECURE . "QUIT\r\n", $original);
        self::assertSame('unknown', $result->recipientStatus());
        self::assertTrue($result->isValid());

        $result = $this->dialogue(
            self::READY . "250-server\r\n250 SMTPUTF8\r\n250 OK\r\n250 OK\r\n",
            self::SECURE . "MAIL FROM:<> SMTPUTF8\r\nRCPT TO:<імя@xn--bcher-kva.de>\r\nQUIT\r\n",
            $original,
        );
        self::assertSame('accepted', $result->recipientStatus());
    }

    public function testUkrainianRecipientKeepsLocalSpellingAndUsesPunycodeOnlyForTheDomain(): void
    {
        $result = $this->dialogue(
            self::READY . "250-server\r\n250 SMTPUTF8\r\n250 OK\r\n250 OK\r\n",
            self::SECURE . "MAIL FROM:<> SMTPUTF8\r\nRCPT TO:<Іван@xn--80a1acn3a.xn--j1amh>\r\nQUIT\r\n",
            'Іван@пошта.укр',
        );
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame('Іван@пошта.укр', $result->email()->original());
        self::assertSame('іван@xn--80a1acn3a.xn--j1amh', $result->canonical());
    }

    public function testUtf8TagKeepsTheSubmittedSpellingOnTheWire(): void
    {
        $result = $this->dialogue(
            self::READY . "250-server\r\n250 SMTPUTF8\r\n250 OK\r\n250 OK\r\n",
            self::SECURE . "MAIL FROM:<> SMTPUTF8\r\nRCPT TO:<Jane+Тест@ukr.net>\r\nQUIT\r\n",
            'Jane+Тест@ukr.net',
        );
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame('Jane+Тест@ukr.net', $result->email()->original());
        self::assertSame('jane+тест@ukr.net', $result->canonical());
    }

    public function testUtf8RecipientKeepsCombiningMarksOnTheWire(): void
    {
        $local = "Jose\u{0301}";
        $result = $this->dialogue(
            self::READY . "250-server\r\n250 SMTPUTF8\r\n250 OK\r\n250 OK\r\n",
            self::SECURE . "MAIL FROM:<> SMTPUTF8\r\nRCPT TO:<{$local}@xn--bcher-kva.de>\r\nQUIT\r\n",
            $local . '@bücher.de',
            settings: ['fingerprint_key' => str_repeat('k', 32)],
        );
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame($local . '@bücher.de', $result->email()->original());
        self::assertSame('josé@xn--bcher-kva.de', $result->canonical());
        self::assertSame(
            (new EmailValidator())->fingerprint('josé@xn--bcher-kva.de', str_repeat('k', 32)),
            $result->email()->fingerprint(),
        );
    }

    public function testUnreachableRoutesFailOpenOnlyAtTheRecipientStage(): void
    {
        $validator = new EmailValidator(self::CONFIG, self::dns(), new SmtpProbe(static fn () => false));
        self::assertUnknown($validator->check(self::ORIGINAL));
        $never = new SmtpProbe(static fn () => self::fail('Unexpected SMTP connection.'));
        $dns = new MailDomainChecker(static fn ($host, $type) => $type === DNS_A ? [['ip' => '127.0.0.1']] : []);
        self::assertUnknown((new EmailValidator(self::CONFIG, $dns, $never))->check(self::ORIGINAL));

        $dns = new MailDomainChecker(static fn () => [['target' => '.', 'pri' => 0]]);
        $validator = new EmailValidator(self::CONFIG, $dns, $never);
        foreach ([
            [self::ORIGINAL, ValidationResult::NULL_MX],
            ['user@mailinator.com', ValidationResult::DISPOSABLE],
            ["user\r\n@example.org", ValidationResult::INVALID_ADDRESS],
            ['user@example.invalid', ValidationResult::UNKNOWN_TLD],
        ] as [$address, $reason]) {
            $result = $validator->check($address);
            self::assertFalse($result->isValid());
            self::assertSame($reason, $result->reason());
            self::assertNull($result->recipientStatus());
        }
    }

    private static function assertUnknown(ValidationResult $result): void
    {
        self::assertSame('unknown', $result->recipientStatus());
        self::assertTrue($result->isValid());
        self::assertNull($result->reason());
        self::assertFalse($result->isRetryable());
        self::assertSame(self::CANONICAL, $result->canonical());
    }

    private static function dns(): MailDomainChecker
    {
        return new MailDomainChecker(static fn (string $host, int $type) => match ([$host, $type]) {
            ['googlemail.com', DNS_MX], ['xn--bcher-kva.de', DNS_MX], ['ukr.net', DNS_MX],
            ['xn--80a1acn3a.xn--j1amh', DNS_MX], ['fastmail.fm', DNS_MX] => [['target' => 'mx.example.org.', 'pri' => 0]],
            ['mx.example.org', DNS_A] => [['ip' => '1.1.1.1'], ['ip' => '1.0.0.1']],
            ['mx.example.org', DNS_AAAA] => [],
            default => self::fail('Unexpected DNS query.'),
        });
    }

    private function dialogue(
        string $response,
        string $expected,
        string $input = self::ORIGINAL,
        bool $tls = true,
        array $settings = [],
    ): ValidationResult {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        try {
            fwrite($server, $response);
            stream_socket_shutdown($server, STREAM_SHUT_WR);
            $probe = new SmtpProbe(
                static function ($endpoint) use ($client) {
                    self::assertSame('tcp://1.1.1.1:25', $endpoint);

                    return $client;
                },
                static function ($stream, $host) use ($tls) {
                    self::assertSame('mx.example.org', $host);

                    return $tls;
                },
            );
            $result = (new EmailValidator($settings + self::CONFIG, self::dns(), $probe))->check($input);
            self::assertFalse(is_resource($client), $result->reason() ?? 'Stream was left open.');
            self::assertSame($expected, stream_get_contents($server));

            return $result;
        } finally {
            fclose($server);
        }
    }
}

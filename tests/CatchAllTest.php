<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class CatchAllTest extends TestCase
{
    private const array CONFIG = [
        'check_smtp' => true,
        'check_smtp_recipient' => true,
        'smtp_ehlo_domain' => 'sender.example.org',
    ];
    private const array ENABLE = ['check_smtp_catch_all' => true];
    private const string ADDRESS = 'Jane.Doe+promo@googlemail.com';
    private const string ACCEPTED = "250 2.1.5 OK\r\n";
    private const string MISSING = "550 5.1.1 Missing\r\n";

    public function testDefaultAndNonBooleanValuesNeverSendAControlRecipient(): void
    {
        foreach ([
            [],
            ['check_smtp_catch_all' => false],
            ['check_smtp_catch_all' => 'true'],
            ['check_smtp_catch_all' => 1],
        ] as $settings) {
            $result = $this->dialogue(self::ACCEPTED, control: false, settings: $settings);
            self::assertSame('accepted', $result->recipientStatus());
            self::assertNull($result->catchAllStatus());
        }
    }

    public function testCatchAllCannotEnableRecipientChecks(): void
    {
        $settings = self::ENABLE + ['check_smtp_recipient' => false];
        foreach ([
            $this->dialogue(null, settings: $settings),
            $this->dialogue(null, checks: ['smtp']),
        ] as $result) {
            self::assertTrue($result->isValid());
            self::assertNull($result->recipientStatus());
            self::assertNull($result->catchAllStatus());
        }
    }

    public function testOnlyAnAcceptedOriginalRecipientCanTriggerTheCheck(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('get');
        $cache->expects(self::never())->method('set');
        foreach ([self::MISSING => 'rejected', "451 Try later\r\n" => 'unknown'] as $reply => $status) {
            $result = $this->dialogue($reply, control: false, cache: $cache);
            self::assertSame($status, $result->recipientStatus());
            self::assertSame($status !== 'rejected', $result->isValid());
            self::assertNull($result->catchAllStatus());
        }
    }

    public function testOneRandomRecipientOnTheSubmittedDomainOnlyAddsMetadata(): void
    {
        foreach ([
            self::ACCEPTED => 'suspected',
            self::MISSING => 'not_detected',
            "550 Policy\r\n" => 'unknown',
            "451 Try later\r\n" => 'unknown',
            "malformed\r\n" => 'unknown',
            '' => 'unknown',
        ] as $reply => $expected) {
            $result = $this->dialogue(self::ACCEPTED . $reply);
            self::assertSame($expected, $result->catchAllStatus());
            self::assertSame('accepted', $result->recipientStatus());
            self::assertTrue($result->isValid());
            self::assertNull($result->reason());
            self::assertSame('janedoe@gmail.com', $result->canonical());
        }
    }

    public function testOnlyTimeoutsAfterAcceptanceProduceAnUnknownCatchAllSignal(): void
    {
        $settings = self::ENABLE + ['smtp_timeout_ms' => 100];
        $result = $this->dialogue('', control: false, settings: $settings, timeout: true);
        self::assertTrue($result->isValid());
        self::assertSame('unknown', $result->recipientStatus());
        self::assertNull($result->catchAllStatus());

        $result = $this->dialogue(self::ACCEPTED, settings: $settings, timeout: true);
        self::assertTrue($result->isValid());
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame('unknown', $result->catchAllStatus());
    }

    public function testNoControlCommandIsSentAfterTheOriginalDeadline(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willReturnCallback(static function () {
            usleep(125000);

            return null;
        });
        $cache->expects(self::never())->method('set');
        $settings = self::ENABLE + ['smtp_timeout_ms' => 100];
        $result = $this->dialogue(self::ACCEPTED, control: false, settings: $settings, cache: $cache);
        self::assertTrue($result->isValid());
        self::assertSame('accepted', $result->recipientStatus());
        self::assertSame('unknown', $result->catchAllStatus());
    }

    public function testCacheReusesOnlyConclusiveSignalsForTheSameOriginalDomain(): void
    {
        $cache = new Repository(new ArrayStore());
        $result = $this->dialogue(self::ACCEPTED . "451 Try later\r\n", cache: $cache);
        self::assertSame('unknown', $result->catchAllStatus());
        $result = $this->dialogue(self::ACCEPTED . self::ACCEPTED, cache: $cache);
        self::assertSame('suspected', $result->catchAllStatus());
        $result = $this->dialogue(self::ACCEPTED, control: false, address: 'Other@GoogleMail.com', cache: $cache);
        self::assertSame('suspected', $result->catchAllStatus());
        $result = $this->dialogue(self::ACCEPTED . self::MISSING, address: 'Other@gmail.com', cache: $cache);
        self::assertSame('not_detected', $result->catchAllStatus());
        $result = $this->dialogue(self::ACCEPTED, control: false, address: 'Test@gmail.com', cache: $cache);
        self::assertSame('not_detected', $result->catchAllStatus());
    }

    public function testCacheTtlIsBoundedAndCanBeDisabled(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willReturn(null);
        $cache->expects(self::once())->method('set')
            ->with(self::matchesRegularExpression('/^[a-f0-9]{64}$/'), 'suspected', 86400)
            ->willReturn(true);
        foreach ([100000, 0] as $ttl) {
            $settings = self::ENABLE + ['catch_all_cache_ttl' => $ttl];
            $result = $this->dialogue(self::ACCEPTED . self::ACCEPTED, settings: $settings, cache: $cache);
            self::assertSame('suspected', $result->catchAllStatus());
        }
    }

    public function testCacheFailuresNeverBlockRegistration(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willThrowException(new RuntimeException());
        $result = $this->dialogue(self::ACCEPTED, control: false, cache: $cache);
        self::assertTrue($result->isValid());
        self::assertSame('unknown', $result->catchAllStatus());

        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willReturn(null);
        $cache->expects(self::once())->method('set')->willThrowException(new RuntimeException());
        $result = $this->dialogue(self::ACCEPTED . self::MISSING, cache: $cache);
        self::assertTrue($result->isValid());
        self::assertSame('not_detected', $result->catchAllStatus());
    }

    private function dialogue(
        ?string $replies,
        bool $control = true,
        array $settings = self::ENABLE,
        string $address = self::ADDRESS,
        ?CacheInterface $cache = null,
        bool $timeout = false,
        ?array $checks = null,
    ): ValidationResult {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        try {
            $dns = new MailDomainChecker(static fn ($host, $type) => match ($type) {
                DNS_MX => [['target' => 'mx.example.org.', 'pri' => 0]],
                DNS_A => [['ip' => '1.1.1.1']],
                DNS_AAAA => [],
            });
            $greeting = "220 ready\r\n250-server\r\n250 STARTTLS\r\n";
            fwrite($server, $greeting . ($replies === null ? '' : "220 go\r\n250 hello\r\n250 sender\r\n" . $replies));
            if (!$timeout) {
                stream_socket_shutdown($server, STREAM_SHUT_WR);
            }
            $probe = new SmtpProbe(static fn () => $client, static fn () => true);
            $validator = new EmailValidator($settings + self::CONFIG, $dns, $probe, cache: $cache);
            $result = $validator->check($address, $checks);
            self::assertFalse(is_resource($client));
            $hello = "EHLO sender.example.org\r\n";
            if ($replies === null) {
                self::assertSame($hello . "QUIT\r\n", stream_get_contents($server));

                return $result;
            }
            $prefix = $hello . "STARTTLS\r\n" . $hello . "MAIL FROM:<>\r\nRCPT TO:<$address>\r\n";
            $domain = preg_quote(strtolower(explode('@', $address)[1]), '/');
            $extra = $control ? "RCPT TO:<[0-9a-f]{32}@$domain>\r\n" : '';
            $expected = '/\\A' . preg_quote($prefix, '/') . $extra . "QUIT\r\n\\z/";
            self::assertMatchesRegularExpression($expected, stream_get_contents($server));

            return $result;
        } finally {
            fclose($server);
        }
    }
}

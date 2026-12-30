<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use P5ych0\EmailValidator\Smtp\SmtpProbe;
use PHPUnit\Framework\TestCase;

final class SmtpProbeTest extends TestCase
{
    private const string NAME = 'sender.example.org';
    private const string IPV4 = '8.8.8.8';
    private const string IPV6 = '2606:4700:4700::1111';

    public function testOnlyTheValidatedIpIsUsedAndNoMailboxIsSent(): void
    {
        foreach ([self::IPV4 => 'tcp://8.8.8.8:25', self::IPV6 => 'tcp://[2606:4700:4700::1111]:25'] as $ip => $endpoint) {
            $this->dialogue(
                "220-mail.example.org\r\n220 Ready\r\n250-mail.example.org\r\n250-8BITMIME\r\n250 OK\r\n",
                true,
                "EHLO sender.example.org\r\nQUIT\r\n",
                $ip,
                $endpoint
            );
        }
    }

    public function testFailedGreetingNeverStartsTheConversation(): void
    {
        foreach ([
            "421 Try later\r\n", "220foo\r\n", "220 bad\n", "220 incomplete", "220-a\r\n250 wrong\r\n",
            '220 '.str_repeat('a', 507)."\r\n", str_repeat("220-more\r\n", 32)."220 OK\r\n",
        ] as $greeting) {
            $this->dialogue($greeting, false, '');
        }
    }

    public function testOnlyCompleteSuccessfulEhloResponsesPass(): void
    {
        foreach ([
            "421 retry\r\n", "500 unavailable\r\n", "250-invalid\r\n551 wrong code\r\n",
            "250-unterminated\r\n", "250-invalid\r\n250!bad\r\n", "250 bad\0bytes\r\n",
        ] as $reply) {
            $this->dialogue("220 ready\r\n".$reply, false, "EHLO sender.example.org\r\nQUIT\r\n");
        }

        $this->dialogue("220\r\n250 ".str_repeat('a', 506)."\r\n", true, "EHLO sender.example.org\r\nQUIT\r\n");
    }

    public function testUntrustedTargetsAndInvalidHellosCannotReachTheConnector(): void
    {
        $probe = new SmtpProbe(static function () {
            self::fail('Unexpected connection attempt.');
        });
        $deadline = hrtime(true) / 1e9 + 1;
        foreach ([
            '', 'mx.example.org', '8.8.8.8:25', '127.0.0.1', '10.0.0.1', '172.17.0.1', '192.168.1.1',
            '100.100.100.200', '169.254.169.254', '192.88.99.1', '192.0.2.1', '224.0.0.1', '255.255.255.255',
            '::1', 'fe80::1', 'fc00::1', 'fec0::2', 'ff02::1', '::ffff:127.0.0.1', '::ffff:7f00:1',
            '64:ff9b::127.0.0.1', '64:ff9b:1::1', '2001::1', '2002:7f00:1::', '2001:db8::1',
            '3fff::1', '2001:4860::5efe:7f00:1', '2001:4860::200:5efe:7f00:1',
        ] as $ip) {
            self::assertFalse($probe->accepts($ip, self::NAME, $deadline), $ip);
        }

        foreach (['localhost', '127.0.0.1', 'bad host.example.org', "sender.example.org\r\nQUIT", 'a@b.org'] as $hello) {
            self::assertFalse($probe->accepts(self::IPV4, $hello, $deadline));
        }
        self::assertFalse($probe->accepts(self::IPV4, self::NAME, $deadline - 2));
        self::assertFalse($probe->accepts(self::IPV4, self::NAME, INF));
    }

    public function testUnavailableServerAndSilentStreamAreInconclusive(): void
    {
        $probe = new SmtpProbe(static fn () => false);
        self::assertFalse($probe->accepts(self::IPV4, self::NAME, hrtime(true) / 1e9 + 1));

        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        try {
            fwrite($server, "220 partial");
            $probe = new SmtpProbe(static fn () => $client);
            $start = hrtime(true) / 1e9;
            self::assertFalse($probe->accepts(self::IPV4, self::NAME, $start + 0.02));
            self::assertLessThan(1.0, hrtime(true) / 1e9 - $start);
            self::assertFalse(is_resource($client));
        } finally {
            fclose($server);
        }
    }

    private function dialogue(
        string $response,
        bool $expected,
        string $transcript,
        string $ip = self::IPV4,
        string $endpoint = 'tcp://8.8.8.8:25'
    ): void {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        try {
            fwrite($server, $response);
            stream_socket_shutdown($server, STREAM_SHUT_WR);
            $probe = new SmtpProbe(static function (string $target, float $seconds) use ($client, $endpoint) {
                self::assertSame($endpoint, $target);
                self::assertGreaterThan(0.0, $seconds);
                self::assertLessThanOrEqual(1.0, $seconds);

                return $client;
            });
            self::assertSame($expected, $probe->accepts($ip, self::NAME, hrtime(true) / 1e9 + 1));
            self::assertFalse(is_resource($client));
            self::assertSame($transcript, stream_get_contents($server));
        } finally {
            fclose($server);
        }
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

use Closure;

/** @internal An optional control recipient is permitted only after the submitted address is accepted. */
final readonly class SmtpProbe
{
    /** @var Closure(string, float): (resource|false) */
    private Closure $connect;

    /** @var Closure(resource, string, float): bool */
    private Closure $startTls;

    /**
     * @param callable(string, float): (resource|false)|null $connect Pinned endpoint and remaining seconds.
     * @param callable(resource, string, float): bool|null $startTls Verified TLS transport for the selected MX.
     */
    public function __construct(?callable $connect = null, ?callable $startTls = null)
    {
        $this->connect = $connect !== null ? $connect(...) : static fn (string $endpoint, float $seconds) =>
            @stream_socket_client($endpoint, timeout: $seconds, context: stream_context_create());
        $this->startTls = $startTls !== null ? $startTls(...) : self::secure(...);
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $binary = inet_pton($ip);
        if (strlen($binary) === 4) {
            // PHP also considers multicast and the old 6to4 relay range global.
            return ord($binary[0]) < 224 && !str_starts_with($ip, '192.88.99.');
        }

        // Restrict IPv6 to global unicast 2000::/3. Exclude transition mechanisms,
        // special assignments and documentation prefixes not covered by older filters.
        return (ord($binary[0]) & 0xe0) === 0x20
            && !str_starts_with($binary, "\x20\x02")  // 6to4
            && !(str_starts_with($binary, "\x20\x01") && ord($binary[2]) < 2)  // 2001::/23, including Teredo
            && !(str_starts_with($binary, "\x3f\xff") && ord($binary[2]) < 16) // 3fff::/20
            && !in_array(substr($binary, 8, 4), ["\x00\x00\x5e\xfe", "\x02\x00\x5e\xfe"], true); // ISATAP
    }

    /** The deadline is absolute, in monotonic seconds (hrtime(true) / 1e9). */
    public function accepts(string $ip, string $ehloName, float $deadline): bool
    {
        $session = $this->handshake($ip, $ehloName, $deadline);
        if ($session === null) {
            return false;
        }

        self::quit($session[0]);

        return true;
    }

    /** Only a failed initial handshake (null) allows the caller to try another route. */
    public function recipient(
        string $ip,
        string $host,
        string $ehloName,
        #[\SensitiveParameter] string $address,
        float $deadline,
        bool $allowPlaintext = false,
        ?CatchAllCheck $catchAll = null,
        ?CatchAllStatus &$catchAllStatus = null,
    ): ?RecipientStatus {
        $catchAllStatus = null;
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !filter_var($address, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)
            || preg_match('/[\p{C}\p{Z}<>"\\\\]/u', $address) !== 0) {
            return RecipientStatus::Unknown;
        }

        $session = $this->handshake($ip, $ehloName, $deadline);
        if ($session === null) {
            return null;
        }

        [$stream, $hello] = $session;
        $canQuit = true;
        try {
            if ($hello->advertises('STARTTLS')) {
                // An offered upgrade must succeed in both modes. No plaintext retry.
                $canQuit = false;
                if (self::command($stream, 'STARTTLS', $deadline)?->code !== 220
                    || !($this->startTls)($stream, $host, $deadline)) {
                    return RecipientStatus::Unknown;
                }

                $canQuit = true;
                // RFC 3207 resets all capabilities after the TLS handshake.
                $hello = self::command($stream, "EHLO $ehloName", $deadline);
            } elseif (!$allowPlaintext) {
                return RecipientStatus::Unknown;
            }

            $utf8 = preg_match('/[^\x00-\x7f]/', $address) === 1;
            if ($hello?->code !== 250 || ($utf8 && !$hello->advertises('SMTPUTF8'))) {
                return RecipientStatus::Unknown;
            }

            $sender = $utf8 ? 'MAIL FROM:<> SMTPUTF8' : 'MAIL FROM:<>';
            if (self::command($stream, $sender, $deadline)?->code !== 250) {
                return RecipientStatus::Unknown;
            }

            // Keep the submitted recipient's verdict independent of any optional control reply.
            $status = self::command($stream, "RCPT TO:<$address>", $deadline)?->recipientStatus() ?? RecipientStatus::Unknown;
            if ($status === RecipientStatus::Accepted && $catchAll !== null) {
                $catchAllStatus = $catchAll->check(
                    explode('@', $address)[1],
                    static fn (string $control) => self::command($stream, "RCPT TO:<$control>", $deadline)?->recipientStatus(),
                );
            }

            return $status;
        } finally {
            if ($canQuit) {
                self::quit($stream);
            } else {
                // Never send plaintext after a failed TLS upgrade.
                fclose($stream);
            }
        }
    }

    /** @return array{resource, SmtpReply}|null */
    private function handshake(string $ip, string $ehloName, float $deadline): ?array
    {
        if (!self::isPublicIp($ip) || !is_finite($deadline)
            || !filter_var($ehloName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.(?!\d+\z)[a-z0-9-]+\z/i', $ehloName)) {
            return null;
        }

        // Pin the validated address. Connecting by hostname would resolve it again.
        $endpoint = str_contains($ip, ':') ? "tcp://[$ip]:25" : "tcp://$ip:25";
        $timeout = $deadline - hrtime(true) / 1e9;
        if ($timeout <= 0) {
            return null;
        }

        $stream = ($this->connect)($endpoint, $timeout);
        if (!is_resource($stream)) {
            return null;
        }
        if (!@stream_set_blocking($stream, false) || SmtpReply::read($stream, $deadline)?->code !== 220) {
            fclose($stream);

            return null;
        }

        $reply = self::command($stream, "EHLO $ehloName", $deadline);
        if ($reply?->code !== 250) {
            self::quit($stream);

            return null;
        }

        return [$stream, $reply];
    }

    /** @param resource $stream */
    private static function command($stream, #[\SensitiveParameter] string $command, float $deadline): ?SmtpReply
    {
        $line = $command . "\r\n";
        if (hrtime(true) / 1e9 >= $deadline || @fwrite($stream, $line) !== strlen($line)) {
            return null;
        }

        return SmtpReply::read($stream, $deadline);
    }

    /** @param resource $stream */
    private static function secure($stream, string $host, float $deadline): bool
    {
        if (!extension_loaded('openssl') || !@stream_context_set_options($stream, ['ssl' => [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ]])) {
            return false;
        }

        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        do {
            $result = @stream_socket_enable_crypto($stream, true, $method);
            if ($result !== 0) {
                return $result === true && hrtime(true) / 1e9 < $deadline;
            }
        } while (SmtpReply::waitForRead($stream, $deadline));

        return false;
    }

    /** @param resource $stream */
    private static function quit($stream): void
    {
        @fwrite($stream, "QUIT\r\n");
        fclose($stream);
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

/** @internal Bounded, complete SMTP replies only. Never return server text to the caller. */
final readonly class SmtpReply
{
    private const int MAX_LINES = 32;
    private const int MAX_LINE_BYTES = 512;

    /** @param list<string> $lines */
    private function __construct(public int $code, private array $lines)
    {
    }

    public function advertises(string $extension): bool
    {
        // Some servers put STARTTLS on the first line. Treat that as an offer
        // even though a conforming EHLO reply starts with the server hostname.
        $offset = $extension === 'STARTTLS' ? 0 : 1;
        foreach (array_slice($this->lines, $offset) as $line) {
            $keyword = preg_split('/[ \t]+/', ltrim($line), 2)[0];
            if (strcasecmp($keyword, $extension) === 0) {
                return true;
            }
        }

        return false;
    }

    public function recipientStatus(): RecipientStatus
    {
        if ($this->code === 250 || $this->code === 251) {
            foreach ($this->lines as $line) {
                if (preg_match('/^[45]\.\d+\.\d+(?:\s|$)/', $line)) {
                    return RecipientStatus::Unknown;
                }
            }

            return RecipientStatus::Accepted;
        }

        // An unqualified 550 may also mean a policy refusal. Require an explicit
        // and consistent "bad destination mailbox" status on the RCPT reply.
        if ($this->code >= 500 && $this->code < 600
            && array_all($this->lines, static fn (string $line) => preg_match('/^5\.1\.1(?:\s|$)/', $line) === 1)) {
            return RecipientStatus::Rejected;
        }

        return RecipientStatus::Unknown;
    }

    /** @param resource $stream */
    public static function read($stream, float $deadline): ?self
    {
        $code = null;
        $lines = [];
        for ($i = 0; $i < self::MAX_LINES; ++$i) {
            $line = '';
            do {
                if (strlen($line) >= self::MAX_LINE_BYTES || hrtime(true) / 1e9 >= $deadline) {
                    return null;
                }
                // TLS may buffer decrypted data or wake a nonblocking read just to
                // process a session ticket. Neither condition ends the SMTP reply.
                $chunk = @fgets($stream, self::MAX_LINE_BYTES + 1 - strlen($line));
                if ($chunk === false || $chunk === '') {
                    if (feof($stream) || !self::waitForRead($stream, $deadline)) {
                        return null;
                    }
                    continue;
                }
                $line .= $chunk;
            } while (!str_ends_with($line, "\n"));

            if (!preg_match('/\A([2-5]\d\d)(?:([ -])([\t\x20-\x7e]*))?\r\n\z/', $line, $match)) {
                return null;
            }
            $code ??= (int) $match[1];
            if ($code !== (int) $match[1] || hrtime(true) / 1e9 >= $deadline) {
                return null;
            }
            $lines[] = $match[3] ?? '';
            if (($match[2] ?? '') !== '-') {
                return new self($code, $lines);
            }
        }

        return null;
    }

    /** @param resource $stream */
    public static function waitForRead($stream, float $deadline): bool
    {
        $remaining = (int) (($deadline - hrtime(true) / 1e9) * 1e6);
        if ($remaining <= 0) {
            return false;
        }
        $read = [$stream];
        $write = $except = null;

        return @stream_select($read, $write, $except, intdiv($remaining, 1000000), $remaining % 1000000) === 1;
    }
}

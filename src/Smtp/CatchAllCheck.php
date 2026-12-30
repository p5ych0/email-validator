<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

use Psr\SimpleCache\CacheInterface;
use Throwable;

/** @internal Called only after the submitted recipient has been accepted. */
final readonly class CatchAllCheck
{
    private const int MAX_TTL = 86400;

    public function __construct(private ?CacheInterface $cache = null, private int $ttl = 3600)
    {
    }

    /** @param callable(string): ?RecipientStatus $probe Sends one control RCPT in the current session. */
    public function check(string $domain, callable $probe): CatchAllStatus
    {
        $domain = strtolower($domain);
        $cache = $this->ttl > 0 ? $this->cache : null;
        $key = hash('sha256', 'p5ych0.email-validator.catch-all.' . $domain);
        $status = CatchAllStatus::Unknown;
        try {
            $cached = $cache?->get($key);
            if ($cached === CatchAllStatus::Suspected->value || $cached === CatchAllStatus::NotDetected->value) {
                return CatchAllStatus::from($cached);
            }

            $control = bin2hex(random_bytes(16)) . '@' . $domain;
            if (strlen($control) > 254) {
                return CatchAllStatus::Unknown;
            }

            $status = match ($probe($control)) {
                RecipientStatus::Accepted => CatchAllStatus::Suspected,
                RecipientStatus::Rejected => CatchAllStatus::NotDetected,
                default => CatchAllStatus::Unknown,
            };
            if ($status !== CatchAllStatus::Unknown) {
                $cache?->set($key, $status->value, min($this->ttl, self::MAX_TTL));
            }
        } catch (Throwable) {
            // Fail open on a cache or probe error. Keep any result obtained before a failed write.
        }

        return $status;
    }
}

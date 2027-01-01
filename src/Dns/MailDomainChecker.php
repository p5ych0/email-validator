<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Dns;

use Closure;
use Generator;

/** Resolve mail routes without making any connections to the advertised servers. */
final readonly class MailDomainChecker
{
    public const string VALID = 'valid';
    public const string INVALID = 'invalid';
    public const string TEMPORARY = 'temporary';
    public const string NULL_MX = 'null_mx';

    private const int MAX_EXCHANGERS = 3;
    private const int MAX_ALIASES = 8;

    /** @var Closure(string, int): (array|false) */
    private Closure $lookup;

    public function __construct(?callable $lookup = null)
    {
        // Absolute names prevent the system resolver from appending local search suffixes.
        $this->lookup = $lookup !== null ? $lookup(...) : static function (string $host, int $type) {
            $records = @dns_get_record($host . '.', $type);
            // PHP can filter CNAMEs out of an MX answer. Check before assuming implicit MX.
            return $type === DNS_MX && $records === [] ? @dns_get_record($host . '.', DNS_CNAME) : $records;
        };
    }

    public function check(string $asciiDomain): string
    {
        $addresses = $this->addresses($asciiDomain);

        return $addresses->valid() ? self::VALID : $addresses->getReturn();
    }

    /**
     * Resolve lazily so a successful check never has to look up the remaining MX hosts.
     * Only use the returned DNS status when there are no usable addresses.
     *
     * @return Generator<int, string, void, string>
     */
    public function addresses(string $asciiDomain): Generator
    {
        $routes = $this->routes($asciiDomain);
        foreach ($routes as $ip) {
            yield $ip;
        }

        return $routes->getReturn();
    }

    /**
     * Each key is the hostname for certificate verification, never for a second lookup.
     *
     * @return Generator<string, string, void, string>
     */
    public function routes(string $asciiDomain): Generator
    {
        $domain = self::hostname($asciiDomain);
        if ($domain === null) {
            return self::INVALID;
        }

        // RFC 5321 §5.1 applies aliases to the recipient domain, never to an explicit MX target.
        $visited = [];
        while (true) {
            $visited[$domain] = true;
            $records = ($this->lookup)($domain, DNS_MX);
            if ($records === false) {
                return self::TEMPORARY;
            }
            $mx = array_filter($records, static fn (array $record): bool => ($record['type'] ?? 'MX') === 'MX');
            $alias = array_find($records, static fn (array $record): bool => ($record['type'] ?? null) === 'CNAME');
            if ($mx || $alias === null) {
                break;
            }
            $target = $alias['target'] ?? null;
            $domain = is_string($target) ? self::hostname($target) : null;
            if ($domain === null || isset($visited[$domain])) {
                return self::INVALID;
            }
            if (count($visited) > self::MAX_ALIASES) {
                return self::TEMPORARY;
            }
        }

        // Only an absent MX permits an implicit exchanger (RFC 5321 §5.1).
        $targets = $mx ? [] : [$domain => 0];
        foreach ($mx as $record) {
            $target = $record['target'] ?? null;
            $priority = $record['pri'] ?? null;

            // RFC 7505 §3. PHP may decode the DNS root as an empty string.
            if ($target === '.' || $target === '') {
                return count($mx) === 1 && $priority === 0 ? self::NULL_MX : self::INVALID;
            }

            if (!is_string($target) || !is_int($priority) || $priority < 0 || $priority > 65535) {
                continue;
            }

            $host = self::hostname($target);
            if ($host !== null) {
                $targets[$host] = min($targets[$host] ?? $priority, $priority);
            }
        }

        asort($targets, SORT_NUMERIC);
        $incomplete = count($targets) > self::MAX_EXCHANGERS;
        $seen = [];
        foreach (array_slice(array_keys($targets), 0, self::MAX_EXCHANGERS) as $host) {
            foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
                $records = ($this->lookup)($host, $type);
                if ($records === false) {
                    $incomplete = true;
                    continue;
                }

                $family = $type === DNS_A ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
                foreach ($records as $record) {
                    // An MX must name the address owner directly (RFC 2181 §10.3).
                    $owner = $record['host'] ?? $host;
                    if ($mx && (!is_string($owner) || self::hostname($owner) !== $host)) {
                        continue;
                    }
                    $ip = $record[$field] ?? null;
                    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, $family) === false) {
                        continue;
                    }

                    $key = inet_pton($ip);
                    if ($key !== false && !isset($seen[$key])) {
                        $seen[$key] = true;
                        yield $host => $ip;
                    }
                }
            }
        }

        if ($incomplete) {
            return self::TEMPORARY;
        }

        return $seen ? self::VALID : self::INVALID;
    }

    private static function hostname(string $value): ?string
    {
        $host = str_ends_with($value, '.') ? substr($value, 0, -1) : $value;
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.(?!\d+\z)[a-z0-9-]+\z/i', $host)) {
            return null;
        }

        return strtolower($host);
    }
}

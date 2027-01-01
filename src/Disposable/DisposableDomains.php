<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Disposable;

use ElliotJReed\DisposableEmail\DisposableEmail;
use P5ych0\EmailValidator\DomainName;

final class DisposableDomains
{
    /** @var array<string, true>|null */
    private static ?array $domains = null;
    private readonly array $overrides;

    public function __construct(array $blocked = [], array $allowed = [])
    {
        $overrides = [];
        foreach ($blocked as $domain) {
            $overrides[DomainName::ascii(trim($domain))] = true;
        }
        foreach ($allowed as $domain) {
            $overrides[DomainName::ascii(trim($domain))] = false;
        }

        $this->overrides = $overrides;
    }

    /** The most specific local override takes priority over the public list. */
    public function contains(string $asciiDomain): bool
    {
        $suffix = $asciiDomain;
        $candidates = [];
        while (($dot = strpos($suffix, '.')) !== false) {
            if (isset($this->overrides[$suffix])) {
                return $this->overrides[$suffix];
            }

            $candidates[] = $suffix;
            $suffix = substr($suffix, $dot + 1);
        }

        // The dependency's email parser rejects SMTPUTF8. Index its public list once
        // and pass only the already validated, IDNA-normalized domain.
        // The upstream list in 7.0.75 omits tempmail.com. Keep application overrides above it.
        self::$domains ??= array_fill_keys([...DisposableEmail::getDomainList(), 'tempmail.com'], true);

        return array_any($candidates, static fn (string $domain): bool => isset(self::$domains[$domain]));
    }
}

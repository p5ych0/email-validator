<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use P5ych0\EmailValidator\Exception\SuspiciousAddress;
use Spoofchecker;

final readonly class SpoofGuard
{
    private Spoofchecker $checker;

    /** @var array<int, array<string, string>> Protected names by label count, built-ins first. */
    private array $protected;

    public function __construct(array $protected)
    {
        $this->checker = new Spoofchecker();
        $domains = [];
        foreach ($protected as $domain) {
            $ascii = DomainName::ascii($domain);
            $domains[substr_count($ascii, '.') + 1][$ascii] = DomainName::unicode($ascii);
        }
        $this->protected = $domains;
    }

    public function verifyPart(#[\SensitiveParameter] string $part): void
    {
        if (!$this->checker->isSuspicious($part, $issues)) {
            return;
        }

        // Only a script change across '+' is acceptable. Mixed numbers, invisible
        // marks and other warnings still apply to the entire local part.
        if ($issues === Spoofchecker::SINGLE_SCRIPT && str_contains($part, '+')
            && array_all(explode('+', $part), fn (#[\SensitiveParameter] string $segment): bool =>
                !$this->checker->isSuspicious($segment)
            )) {
            return;
        }

        throw new SuspiciousAddress('Suspicious characters in the address.');
    }

    public function verify(#[\SensitiveParameter] array $localParts, string $ascii): void
    {
        $labels = explode('.', DomainName::unicode($ascii));
        // A Cyrillic name with a Latin TLD is legitimate. Check each label separately.
        foreach (array_merge($localParts, $labels) as $part) {
            $this->verifyPart($part);
        }

        foreach ($this->protected as $depth => $names) {
            if (count($labels) < $depth) {
                continue;
            }
            $suffix = implode('.', array_slice($labels, -$depth));
            foreach ($names as $name) {
                // A later lookalike cannot displace a protected name. Still check more specific names.
                if ($suffix === $name) {
                    break;
                }
                if ($this->resembles($suffix, $name)) {
                    throw new SuspiciousAddress('Domain resembles a protected domain.');
                }
            }
        }
    }

    private function resembles(string $suffix, string $protected): bool
    {
        if ($this->checker->areConfusable($suffix, $protected)) {
            return true;
        }

        // IDNA lowercases capital I before ICU can compare it to l. Compare
        // i/l/1 and o/0 only for protected names, never for routing or keys.
        if (strtr($suffix, 'i10', 'llo') === strtr($protected, 'i10', 'llo')) {
            return true;
        }

        // Unicode 15 maps Cyrillic palochka to i, newer tables to l. Only compare,
        // never use either replacement for routing or canonical identity.
        if (!str_contains($suffix, "\u{04CF}")) {
            return false;
        }

        return $this->checker->areConfusable(str_replace("\u{04CF}", 'l', $suffix), $protected)
            || $this->checker->areConfusable(str_replace("\u{04CF}", 'i', $suffix), $protected);
    }
}

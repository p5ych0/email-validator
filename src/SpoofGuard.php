<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use P5ych0\EmailValidator\Exception\SuspiciousAddress;
use Spoofchecker;

final readonly class SpoofGuard
{
    private Spoofchecker $checker;

    /** @var array<string, string> */
    private array $protected;

    public function __construct(array $protected)
    {
        $this->checker = new Spoofchecker();
        $domains = [];
        foreach ($protected as $domain) {
            $ascii = DomainName::ascii($domain);
            $domains[$ascii] = DomainName::unicode($ascii);
        }
        $this->protected = $domains;
    }

    public function verifyPart(string $part): void
    {
        if ($this->checker->isSuspicious($part)) {
            throw new SuspiciousAddress('Suspicious characters in the address.');
        }
    }

    public function verify(array $localParts, string $ascii): void
    {
        $labels = explode('.', DomainName::unicode($ascii));
        // A Cyrillic name with a Latin TLD is legitimate. Check each label separately.
        foreach (array_merge($localParts, $labels) as $part) {
            $this->verifyPart($part);
        }

        foreach ($this->protected as $domain => $name) {
            $depth = substr_count($domain, '.') + 1;
            $suffix = implode('.', array_slice($labels, -$depth));
            if ($suffix !== $name && $this->resembles($suffix, $name)) {
                throw new SuspiciousAddress('Domain resembles a protected domain.');
            }
        }
    }

    private function resembles(string $suffix, string $protected): bool
    {
        if ($this->checker->areConfusable($suffix, $protected)) {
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

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Normalizer;
use P5ych0\EmailValidator\Exception\InvalidDomain;

/** DNS names only. No IP literals, single-label hosts, trailing dot or search suffix. */
final class DomainName
{
    public const int MAX_INPUT_BYTES = 1024;
    private const int FLAGS = IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ;

    public static function ascii(string $domain): string
    {
        if ($domain === '' || strlen($domain) > self::MAX_INPUT_BYTES || preg_match('/[\p{C}\p{Z}]/u', $domain) !== 0) {
            throw new InvalidDomain('Invalid domain characters.');
        }

        $ascii = idn_to_ascii($domain, self::FLAGS | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info);
        if ($ascii === false || $info['errors'] || !self::isValidAscii($ascii)) {
            throw new InvalidDomain('Expected a fully qualified mail domain.');
        }

        // UTS #46 can silently remove characters or map a compatibility glyph to ASCII.
        if (preg_match('/[^\x00-\x7F]/', $domain)) {
            $labels = explode('.', self::unicode($ascii));
            foreach (explode('.', $domain) as $index => $label) {
                if (preg_match('/[^\x00-\x7F]/', $label)
                    && self::lowerLabel($label) !== ($labels[$index] ?? null)) {
                    throw new InvalidDomain('Ambiguous IDN representation.');
                }
            }
        }

        return $ascii;
    }

    /** @internal Check DNS syntax without changing the spelling used for transport. */
    public static function isValidAscii(string $domain): bool
    {
        return strlen($domain) <= 253
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/\.(?:[a-z]{2,63}|xn--[a-z0-9-]+)\z/i', $domain) === 1;
    }

    private static function lowerLabel(string $label): string
    {
        // IDNA lowercases code points independently, including Greek capital sigma.
        $lower = array_map(static fn (string $char) => mb_strtolower($char, 'UTF-8'), mb_str_split($label, 1, 'UTF-8'));

        return Normalizer::normalize(implode('', $lower));
    }

    public static function unicode(string $ascii): string
    {
        $name = idn_to_utf8($ascii, self::FLAGS | IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46, $info);
        if ($name === false || $info['errors']) {
            throw new InvalidDomain('Malformed international domain.');
        }

        return $name;
    }
}

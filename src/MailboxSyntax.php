<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use IntlChar;

/** @internal Shared by the signup parser and the SMTP recipient check. */
final class MailboxSyntax
{
    // RFC 5322 §3.2.3 ASCII atext plus UTF8-non-ascii from RFC 6531 §3.3.
    private const string ATEXT = '[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\x{80}-\x{10FFFF}-]';
    private const string DOT_ATOM = '/\A' . self::ATEXT . '++(?:\.' . self::ATEXT . '++)*\z/u';

    public static function isValid(#[\SensitiveParameter] string $address): bool
    {
        if (strlen($address) > 254) {
            return false;
        }

        $at = strpos($address, '@');
        if ($at === false || $at > 64) {
            return false;
        }

        $local = substr($address, 0, $at);

        if (preg_match(self::DOT_ATOM, $local) !== 1 || !DomainName::isValidAscii(substr($address, $at + 1))) {
            return false;
        }
        if (!preg_match('/[^\x00-\x7f]/', $local)) {
            return true;
        }

        // Signup restrictions beyond SMTPUTF8. Each atom needs a base before a combining mark.
        if (preg_match('/[\p{C}\p{Z}\x{2800}]|(?:\A|\.)\p{M}/u', $local) !== 0) {
            return false;
        }

        return !array_any(mb_str_split($local, 1, 'UTF-8'), static fn (string $char): bool =>
            IntlChar::hasBinaryProperty($char, IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT)
        );
    }
}

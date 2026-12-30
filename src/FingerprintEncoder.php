<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use InvalidArgumentException;

/** @internal Encode whole leading bytes of an HMAC-SHA-256 digest without padding. */
final readonly class FingerprintEncoder
{
    private string $format;
    private int $bytes;

    public function __construct(mixed $format, mixed $length)
    {
        $this->format = is_string($format) ? strtolower($format) : '';
        if (!in_array($this->format, ['hex', 'base64url'], true)) {
            throw new InvalidArgumentException('fingerprint_format must be hex or base64url.');
        }

        if (!is_int($length)) {
            throw new InvalidArgumentException('fingerprint_length must be an integer character count.');
        }

        if ($this->format === 'hex') {
            if ($length < 32 || $length > 64 || $length % 2 !== 0) {
                throw new InvalidArgumentException('Hex fingerprint_length must be even and between 32 and 64.');
            }
            $this->bytes = intdiv($length, 2);
        } else {
            // A final group of just one Base64URL character cannot encode a byte.
            if ($length < 22 || $length > 43 || $length % 4 === 1) {
                throw new InvalidArgumentException(
                    'Base64URL fingerprint_length must be 22 to 43, excluding 25, 29, 33, 37 and 41.',
                );
            }
            $this->bytes = intdiv($length * 3, 4);
        }
    }

    public function encode(#[\SensitiveParameter] string $digest): string
    {
        $prefix = substr($digest, 0, $this->bytes);

        return $this->format === 'hex'
            ? bin2hex($prefix)
            : rtrim(strtr(base64_encode($prefix), '+/', '-_'), '=');
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use InvalidArgumentException;
use Normalizer;
use P5ych0\EmailValidator\Exception\InvalidAddress;

/** @internal Only comparison keys use this policy. */
enum LocalPartCase: string
{
    case Provider = 'provider';
    case Ascii = 'ascii';
    case Unicode = 'unicode';

    public static function fromConfig(#[\SensitiveParameter] array $config): self
    {
        if (array_key_exists('local_part_case', $config)) {
            $value = $config['local_part_case'];
            $mode = is_string($value) ? self::tryFrom($value) : null;

            return $mode ?? throw new InvalidArgumentException('Set local_part_case to provider, ascii or unicode.');
        }
        if (array_key_exists('lowercase_ascii_local_part', $config)) {
            return match ($config['lowercase_ascii_local_part']) {
                true => self::Ascii,
                false => self::Provider,
                default => throw new InvalidArgumentException('Set lowercase_ascii_local_part to true or false.'),
            };
        }

        return self::Unicode;
    }

    public function apply(#[\SensitiveParameter] string $local, bool $providerLowercase): string
    {
        if ($this === self::Unicode) {
            if (!preg_match('/[^\x00-\x7f]/', $local)) {
                return strtolower($local);
            }

            // Unicode D145. Decompose before folding, then store the equivalent NFC key.
            $decomposed = Normalizer::normalize($local, Normalizer::FORM_D);
            if ($decomposed === false) {
                throw new InvalidAddress('Cannot decompose the local part.');
            }
            $folded = mb_convert_case($decomposed, MB_CASE_FOLD, 'UTF-8');
            $composed = Normalizer::normalize($folded, Normalizer::FORM_C);

            return $composed === false ? throw new InvalidAddress('Cannot compose the local part.') : $composed;
        }
        if ($providerLowercase) {
            return mb_strtolower($local, 'UTF-8');
        }

        return $this === self::Ascii ? strtolower($local) : $local;
    }
}

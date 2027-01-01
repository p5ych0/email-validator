<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Facades;

use Illuminate\Support\Facades\Facade;
use P5ych0\EmailValidator\Email;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\ValidationResult;
use RuntimeException;

/**
 * @method static ValidationResult check(string $email, ?array $checks = null)
 * @method static bool isValid(string $email, ?array $checks = null)
 * @method static string canonicalize(string $email)
 * @method static Email parse(string $email)
 * @method static string fingerprint(string $email, ?string $key = null) Uses a canonical address and a key of at least 32 bytes. Defaults to 32 lowercase hex characters.
 *
 * @see EmailValidator
 */
final class Validator extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EmailValidator::class;
    }

    // Calling the parent dispatcher would expose the original argument array in its own frame.
    public static function __callStatic($method, #[\SensitiveParameter] $args)
    {
        $instance = static::getFacadeRoot();
        if (!$instance) {
            throw new RuntimeException('A facade root has not been set.');
        }

        return $instance->$method(...$args);
    }
}

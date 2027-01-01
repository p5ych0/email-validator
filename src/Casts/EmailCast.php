<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use P5ych0\EmailValidator\Email;

/** @implements CastsAttributes<Email, Email|string> */
final class EmailCast implements CastsAttributes, SerializesCastableAttributes
{
    use WritesEmail;

    // Never sync derived columns back to a model just because it was read.
    public bool $withoutObjectCaching = true;

    public function get(
        #[\SensitiveParameter] Model $model,
        string $key,
        #[\SensitiveParameter] mixed $value,
        #[\SensitiveParameter] array $attributes,
    ): ?Email {
        return $this->parseEmail($value);
    }

    public function serialize(
        #[\SensitiveParameter] Model $model,
        string $key,
        #[\SensitiveParameter] mixed $value,
        #[\SensitiveParameter] array $attributes,
    ): ?string {
        return $value?->original();
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Casts;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use P5ych0\EmailValidator\Email;
use P5ych0\EmailValidator\EmailValidator;

/** @internal */
trait WritesEmail
{
    /** @var list<string> */
    private readonly array $columns;

    public function __construct(private readonly string $mode = 'original', string ...$columns)
    {
        if (!in_array($mode, ['original', 'full'], true)
            || ($columns !== [] && ($mode !== 'full' || count($columns) !== 2))) {
            throw new InvalidArgumentException('Use original, full or full,canonical_column,fingerprint_column.');
        }

        foreach ($columns as $column) {
            if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column)) {
                throw new InvalidArgumentException('Use plain column names for the email cast.');
            }
        }

        $this->columns = array_values($columns);
    }

    /** @return array<string, string|null>|string|null */
    public function set(
        #[\SensitiveParameter] Model $model,
        string $key,
        #[\SensitiveParameter] mixed $value,
        #[\SensitiveParameter] array $attributes,
    ): array|string|null {
        $email = $this->parseEmail($value);

        if ($this->mode === 'original') {
            return $email?->original();
        }

        [$canonical, $fingerprint] = $this->columns ?: [$key . '_canonical', $key . '_fingerprint'];
        if (count(array_unique(array_map('strtolower', [$key, $canonical, $fingerprint]))) !== 3) {
            throw new InvalidArgumentException('Email, canonical and fingerprint columns must be distinct.');
        }

        return [
            $key => $email?->original(),
            $canonical => $email?->canonical(),
            $fingerprint => $email?->fingerprint(),
        ];
    }

    private function parseEmail(#[\SensitiveParameter] mixed $value): ?Email
    {
        if ($value === null) {
            return null;
        }

        // Recompute derived values using the application's own rules and key.
        if ($value instanceof Email) {
            $value = $value->original();
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException('Expected an email string, an Email instance or null.');
        }

        return Container::getInstance()->make(EmailValidator::class)->parse($value);
    }
}

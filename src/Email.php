<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use JsonSerializable;
use LogicException;
use Stringable;

/** An immutable mailbox value. Only the submitted address is exposed as text or JSON. */
final readonly class Email implements Stringable, JsonSerializable
{
    /** @internal Use EmailValidator::parse() or ValidationResult::email(). */
    public function __construct(
        #[\SensitiveParameter] private string $original,
        #[\SensitiveParameter] private string $canonical,
        #[\SensitiveParameter] private ?string $fingerprint,
    ) {
    }

    public function original(): string
    {
        return $this->original;
    }

    public function canonical(): string
    {
        return $this->canonical;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint ?? throw new LogicException(
            'A fingerprint requires fingerprint_key and a canonical address that passes local spoof checks.'
        );
    }

    public function __toString(): string
    {
        return $this->original;
    }

    public function jsonSerialize(): string
    {
        return $this->original;
    }
}

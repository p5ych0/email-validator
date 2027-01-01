<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use P5ych0\EmailValidator\Smtp\CatchAllStatus;
use P5ych0\EmailValidator\Smtp\RecipientStatus;

final readonly class ValidationResult
{
    public const string INVALID_ADDRESS = 'invalid_address';
    public const string INVALID_DOMAIN = 'invalid_domain';
    public const string UNKNOWN_TLD = 'unknown_tld';
    public const string SUSPICIOUS = 'suspicious';
    public const string DISPOSABLE = 'disposable';
    public const string NO_MAIL = 'no_mail';
    public const string NULL_MX = 'null_mx';
    public const string DNS_TEMPORARY = 'dns_temporary';
    public const string SMTP_UNAVAILABLE = 'smtp_unavailable';
    public const string SMTP_NO_PUBLIC_ROUTE = 'smtp_no_public_route';
    public const string RECIPIENT_REJECTED = 'recipient_rejected';

    private function __construct(
        #[\SensitiveParameter] private ?string $canonical,
        private ?string $reason,
        private ?RecipientStatus $recipient = null,
        private ?CatchAllStatus $catchAll = null,
        #[\SensitiveParameter] private ?Email $email = null,
    ) {
    }

    public static function accepted(#[\SensitiveParameter] string $canonical): self
    {
        return new self($canonical, null);
    }

    public static function rejected(string $reason): self
    {
        return new self(null, $reason);
    }

    public static function forRecipient(
        #[\SensitiveParameter] string $canonical,
        RecipientStatus $status,
        ?CatchAllStatus $catchAll = null,
    ): self {
        return $status === RecipientStatus::Rejected
            ? new self(null, self::RECIPIENT_REJECTED, $status)
            : new self($canonical, null, $status, $catchAll);
    }

    /** @internal Attach the submitted mailbox to a successful validation. */
    public function withEmail(#[\SensitiveParameter] Email $email): self
    {
        if ($email->canonical() !== $this->canonical) {
            throw new \LogicException('The email must match the accepted address.');
        }

        return new self($this->canonical, null, $this->recipient, $this->catchAll, $email);
    }

    public function email(): ?Email
    {
        return $this->email;
    }

    /** Informational only. Null when the control check was disabled or skipped. */
    public function catchAllStatus(): ?string
    {
        return $this->catchAll?->value;
    }

    /** Null when disabled or skipped. An inconclusive result does not block registration. */
    public function recipientStatus(): ?string
    {
        return $this->recipient?->value;
    }

    public function isValid(): bool
    {
        return $this->reason === null;
    }

    public function isRetryable(): bool
    {
        return in_array($this->reason, [self::DNS_TEMPORARY, self::SMTP_UNAVAILABLE], true);
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function canonical(): ?string
    {
        return $this->canonical;
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Smtp;

use Generator;
use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\DomainName;
use P5ych0\EmailValidator\Exception\InvalidDomain;
use P5ych0\EmailValidator\ValidationResult;

/** @internal One time budget per validation. DNS resolution uses the system resolver's timeouts. */
final readonly class SmtpCheck
{
    private const int MAX_ATTEMPTS = 3;

    private string $identity;

    public function __construct(
        private SmtpProbe $probe,
        ?string $ehloDomain,
        private int $timeoutMs,
        private bool $allowPlaintext = false,
        private ?CatchAllCheck $catchAll = null,
    ) {
        if ($timeoutMs < 100 || $timeoutMs > 10000) {
            throw new InvalidArgumentException('smtp_timeout_ms must be between 100 and 10000.');
        }
        try {
            $this->identity = DomainName::ascii($ehloDomain ?? '');
        } catch (InvalidDomain $e) {
            throw new InvalidArgumentException('Set smtp_ehlo_domain to the fully qualified client hostname.', 0, $e);
        }
    }

    /**
     * @param Generator<string, string, void, string> $routes MX hostname to validated IP address.
     */
    public function validate(
        Generator $routes,
        #[\SensitiveParameter] string $canonical,
        #[\SensitiveParameter] ?string $recipient,
    ): ValidationResult {
        $deadline = hrtime(true) / 1e9 + $this->timeoutMs / 1000;
        $attempts = 0;
        $exhausted = false;
        foreach ($routes as $host => $ip) {
            if (hrtime(true) / 1e9 >= $deadline) {
                $exhausted = true;
                break;
            }
            if (!SmtpProbe::isPublicIp($ip)) {
                continue;
            }
            if ($recipient !== null) {
                $status = $this->probe->recipient(
                    $ip,
                    $host,
                    $this->identity,
                    $recipient,
                    $deadline,
                    $this->allowPlaintext,
                    $this->catchAll,
                    $catchAllStatus,
                );
                // Only try another route before a session starts. Never repeat the submitted recipient.
                if ($status !== null) {
                    return ValidationResult::forRecipient($canonical, $status, $catchAllStatus);
                }
            } elseif ($this->probe->accepts($ip, $this->identity, $deadline)) {
                return ValidationResult::accepted($canonical);
            }
            if (++$attempts >= self::MAX_ATTEMPTS || hrtime(true) / 1e9 >= $deadline) {
                break;
            }
        }

        if ($recipient !== null) {
            return ValidationResult::forRecipient($canonical, RecipientStatus::Unknown);
        }
        if ($attempts > 0 || $exhausted) {
            return ValidationResult::rejected(ValidationResult::SMTP_UNAVAILABLE);
        }

        return ValidationResult::rejected($routes->getReturn() === MailDomainChecker::TEMPORARY
            ? ValidationResult::DNS_TEMPORARY
            : ValidationResult::SMTP_NO_PUBLIC_ROUTE);
    }
}

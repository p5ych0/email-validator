<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use InvalidArgumentException;
use P5ych0\EmailValidator\Disposable\DisposableDomains;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Exception\BadDomainTLD;
use P5ych0\EmailValidator\Exception\EmailValidationException;
use P5ych0\EmailValidator\Exception\InvalidAddress;
use P5ych0\EmailValidator\Exception\InvalidDomain;
use P5ych0\EmailValidator\Exception\SuspiciousAddress;
use P5ych0\EmailValidator\Smtp\CatchAllCheck;
use P5ych0\EmailValidator\Smtp\SmtpCheck;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameterValue;

final readonly class EmailValidator
{
    private Canonicalizer $canonicalizer;
    private FingerprintEncoder $fingerprintEncoder;
    private ?SensitiveParameterValue $fingerprintKey;
    private DisposableDomains $disposable;
    private MailDomainChecker $dns;
    private CheckSet $defaults;
    private ?SmtpCheck $smtp;

    public function __construct(
        #[\SensitiveParameter] array $config = [],
        ?MailDomainChecker $dns = null,
        ?SmtpProbe $smtp = null,
        ?CacheInterface $cache = null,
    ) {
        $localPartCase = LocalPartCase::fromConfig($config);
        $config += require __DIR__ . '/../config/email-validator.php';
        $key = $config['fingerprint_key'];
        if ($key !== null && (!is_string($key) || strlen($key) < 32)) {
            throw new InvalidArgumentException('Set fingerprint_key to a dedicated secret of at least 32 random bytes.');
        }
        $this->fingerprintKey = $key === null ? null : new SensitiveParameterValue($key);
        $this->fingerprintEncoder = new FingerprintEncoder(
            $config['fingerprint_format'],
            $config['fingerprint_length'],
        );
        $this->canonicalizer = new Canonicalizer(
            $config['domain_rules'],
            $config['protected_domains'],
            $localPartCase,
        );
        $this->disposable = new DisposableDomains(
            $config['blocked_domains'],
            $config['allowed_domains'],
        );
        $this->defaults = CheckSet::fromConfig($config);
        $this->dns = $dns ?? new MailDomainChecker();
        $this->smtp = $this->defaults->smtp
            ? new SmtpCheck(
                $smtp ?? new SmtpProbe(),
                $config['smtp_ehlo_domain'],
                $config['smtp_timeout_ms'],
                allowPlaintext: $config['smtp_tls_mode'] === 'opportunistic',
                catchAll: $this->defaults->smtpRecipient && $config['check_smtp_catch_all'] === true
                    ? new CatchAllCheck($cache, $config['catch_all_cache_ttl'])
                    : null,
            )
            : null;
    }

    /**
     * Check syntax and spoofing offline, independently of DNS and disposable status.
     *
     * @throws EmailValidationException
     */
    public function canonicalize(#[\SensitiveParameter] string $email): string
    {
        return $this->canonicalizer->parse($email)['canonical'];
    }

    /** Parse a mailbox locally, without consulting disposable lists, DNS or SMTP. */
    public function parse(#[\SensitiveParameter] string $email): Email
    {
        return $this->value($email, $this->canonicalize($email));
    }

    private function value(
        #[\SensitiveParameter] string $original,
        #[\SensitiveParameter] string $canonical,
    ): Email {
        $digest = null;
        if ($this->fingerprintKey !== null) {
            try {
                $digest = $this->fingerprint($canonical);
            } catch (EmailValidationException|InvalidArgumentException) {
                // A relaxed validation rule must never bypass fingerprint() safeguards.
            }
        }

        return new Email($original, $canonical, $digest);
    }

    /**
     * Return the configured HMAC-SHA-256 fingerprint of an already canonical address.
     * The default is 32 lowercase hexadecimal characters.
     *
     * @throws InvalidArgumentException If the address would change or the key is shorter than 32 bytes.
     * @throws EmailValidationException If the address fails local syntax or spoof checks.
     */
    public function fingerprint(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] ?string $key = null,
    ): string {
        $key ??= $this->fingerprintKey?->getValue();
        if ($key === null || strlen($key) < 32) {
            throw new InvalidArgumentException('Use a dedicated secret of at least 32 random bytes.');
        }

        if ($this->canonicalize($email) !== $email) {
            throw new InvalidArgumentException('Pass an already canonical address to fingerprint().');
        }

        return $this->fingerprintEncoder->encode(hash_hmac('sha256', $email, $key, binary: true));
    }

    /** @param list<Check|string>|null $checks */
    public function isValid(#[\SensitiveParameter] string $email, ?array $checks = null): bool
    {
        return $this->validate($email, $this->defaults->select($checks))->isValid();
    }

    /**
     * @param list<Check|string>|null $checks Null uses the configured defaults. An empty list checks syntax only.
     * @throws InvalidArgumentException For unknown checks or a disabled network dependency.
     */
    public function check(#[\SensitiveParameter] string $email, ?array $checks = null): ValidationResult
    {
        $result = $this->validate($email, $this->defaults->select($checks));
        $canonical = $result->canonical();

        return $canonical === null ? $result : $result->withEmail($this->value($email, $canonical));
    }

    private function validate(#[\SensitiveParameter] string $email, CheckSet $selected): ValidationResult
    {
        try {
            $address = $this->canonicalizer->parse($email, $selected->tld, $selected->spoof);
        } catch (BadDomainTLD $e) {
            return ValidationResult::rejected(ValidationResult::UNKNOWN_TLD);
        } catch (InvalidDomain $e) {
            return ValidationResult::rejected(ValidationResult::INVALID_DOMAIN);
        } catch (SuspiciousAddress $e) {
            return ValidationResult::rejected(ValidationResult::SUSPICIOUS);
        } catch (InvalidAddress $e) {
            return ValidationResult::rejected(ValidationResult::INVALID_ADDRESS);
        }

        if ($selected->disposable && $this->disposable->contains($address['domain'])) {
            return ValidationResult::rejected(ValidationResult::DISPOSABLE);
        }

        if (!$selected->dns) {
            return ValidationResult::accepted($address['canonical']);
        }

        $addresses = $this->dns->routes($address['domain']);
        if (!$addresses->valid()) {
            return ValidationResult::rejected(match ($addresses->getReturn()) {
                MailDomainChecker::TEMPORARY => ValidationResult::DNS_TEMPORARY,
                MailDomainChecker::NULL_MX => ValidationResult::NULL_MX,
                MailDomainChecker::INVALID => ValidationResult::NO_MAIL,
            });
        }

        if (!$selected->smtp) {
            return ValidationResult::accepted($address['canonical']);
        }

        return $this->smtp->validate(
            $addresses,
            $address['canonical'],
            $selected->smtpRecipient ? $address['original'] : null,
        );
    }
}

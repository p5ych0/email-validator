<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Arubacao\TldChecker\Validator as TldValidator;
use InvalidArgumentException;
use P5ych0\EmailValidator\Exception\BadDomainTLD;
use P5ych0\EmailValidator\Exception\InvalidAddress;

/** @internal */
final readonly class Canonicalizer
{
    private const array GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];
    private const array PROTON_DOMAINS = ['proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me'];
    private const array TAGGED = ['strip_plus', 'lowercase'];
    private const array TAGGED_DOMAINS = [
        'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'icloud.com', 'me.com', 'mac.com',
        'fastmail.ca', 'fastmail.cn', 'fastmail.com', 'fastmail.com.au', 'fastmail.fm',
        'fastmail.im', 'fastmail.in', 'fastmail.jp', 'fastmail.mx', 'fastmail.net',
        'fastmail.org', 'fastmail.to', 'fastmail.tw', 'mailbox.org',
    ];
    // Yahoo's disposable nickname can differ from the account name. Keep the entire local part.
    private const array CASE_ONLY_DOMAINS = [
        'yahoo.com', 'yahoo.co.uk', 'yahoo.fr', 'myyahoo.com', 'ymail.com', 'rocketmail.com',
        'aol.com', 'gmx.de',
    ];
    private const array SEPARATORS = ['ignore_dots' => '.', 'ignore_dashes' => '-', 'ignore_underscores' => '_'];

    private array $rules;
    private SpoofGuard $guard;

    public function __construct(
        array $domainRules,
        array $protectedDomains,
        private LocalPartCase $localPartCase = LocalPartCase::Unicode,
    ) {
        $options = ['strip_plus', 'lowercase', ...array_keys(self::SEPARATORS)];
        $policies = array_fill_keys(self::GMAIL_DOMAINS, [...self::TAGGED, 'ignore_dots'])
            + array_fill_keys(self::PROTON_DOMAINS, [...self::TAGGED, 'ignore_dots', 'ignore_dashes', 'ignore_underscores'])
            + array_fill_keys(self::TAGGED_DOMAINS, self::TAGGED)
            + array_fill_keys(['hey.com', 'runbox.com'], ['strip_plus'])
            + array_fill_keys(self::CASE_ONLY_DOMAINS, ['lowercase']);
        foreach ($domainRules as $domain => $rules) {
            $domain = DomainName::ascii($domain);
            if (in_array($domain, self::GMAIL_DOMAINS, true)) {
                throw new InvalidArgumentException('Gmail and Googlemail share a fixed canonicalization policy.');
            }
            if (!is_array($rules) || !array_is_list($rules)
                || array_any($rules, static fn ($rule) => !in_array($rule, $options, true))) {
                throw new InvalidArgumentException('Unknown canonicalization rule for ' . $domain);
            }
            $policies[$domain] = $rules;
        }

        $this->rules = $policies;
        $this->guard = new SpoofGuard(array_merge(
            self::GMAIL_DOMAINS,
            self::PROTON_DOMAINS,
            ['outlook.com', 'hotmail.com', 'icloud.com', 'yahoo.com'],
            $protectedDomains
        ));
    }

    /** @return array{domain: string, original: string, canonical: string} */
    public function parse(
        #[\SensitiveParameter] string $email,
        bool $checkTld = false,
        bool $checkSpoof = true,
    ): array {
        if (strlen($email) > 64 + 1 + DomainName::MAX_INPUT_BYTES || substr_count($email, '@') !== 1 || str_contains($email, '"')) {
            throw new InvalidAddress('Expected a single unquoted mailbox.');
        }

        [$local, $rawDomain] = explode('@', $email);
        $domain = DomainName::ascii($rawDomain);
        self::validateMailbox($local, $domain);
        if ($checkTld && !TldValidator::endsWithTld($domain)) {
            throw new BadDomainTLD('Unknown top-level domain.');
        }

        $canonicalDomain = $domain === 'googlemail.com' ? 'gmail.com' : $domain;
        $canonicalLocal = $this->normalizeLocal($local, $domain, $checkSpoof);
        if ($canonicalLocal !== $local || $canonicalDomain !== $domain) {
            self::validateMailbox($canonicalLocal, $canonicalDomain);
            if ($checkSpoof && $this->localPartCase === LocalPartCase::Unicode && $canonicalLocal !== $local) {
                $this->guard->verifyPart($canonicalLocal);
            }
        }

        return [
            'domain' => $domain,
            // Keep the submitted address intact. Encode international domain names for SMTP.
            'original' => preg_match('/[^\x00-\x7f]/', $rawDomain) ? $local . '@' . $domain : $email,
            'canonical' => $canonicalLocal . '@' . $canonicalDomain,
        ];
    }

    private function normalizeLocal(#[\SensitiveParameter] string $local, string $domain, bool $checkSpoof): string
    {
        $rules = $this->rules[$domain] ?? [];
        if ($checkSpoof) {
            $this->guard->verify([$local], $domain);
        }
        if (in_array('strip_plus', $rules, true)) {
            $local = explode('+', $local, 2)[0];
            if ($local === '' || str_ends_with($local, '.')) {
                throw new InvalidAddress('Invalid mailbox before plus tag.');
            }
        }
        if (in_array($domain, self::GMAIL_DOMAINS, true) && !preg_match('/^[a-zA-Z0-9.]+\z/', $local)) {
            throw new InvalidAddress('Invalid Gmail username.');
        }
        foreach (self::SEPARATORS as $rule => $separator) {
            if (in_array($rule, $rules, true)) {
                $local = str_replace($separator, '', $local);
            }
        }
        return $this->localPartCase->apply($local, in_array('lowercase', $rules, true));
    }

    private static function validateMailbox(#[\SensitiveParameter] string $local, string $domain): void
    {
        if (!MailboxSyntax::isValid($local . '@' . $domain)) {
            throw new InvalidAddress('Invalid mailbox syntax or length.');
        }
    }
}

<?php

declare(strict_types=1);

return [
    // Number of output characters. Both formats encode 16 to 32 whole HMAC bytes.
    // hex: even lengths 32 to 64. base64url: 22 to 43, excluding lengths 1 modulo 4.
    'fingerprint_format' => 'hex',
    'fingerprint_length' => 32,

    // Reject unknown top-level domains before loading the disposable list or querying DNS.
    'check_tld' => true,

    // Defaults for check(), isValid() and safe_email. Explicit lists select local checks per call.
    'check_spoof' => true,
    'check_disposable' => true,

    // When enabled, an inconclusive DNS response will fail validation with a retryable reason.
    'check_dns' => true,

    // SMTP requires DNS and an explicit boolean opt-in. Use the client's own public FQDN.
    'check_smtp' => false,
    // Requires DNS and SMTP. The original recipient is sent only when explicitly enabled.
    'check_smtp_recipient' => false,
    // 'opportunistic' permits an unencrypted recipient only when STARTTLS is absent.
    'smtp_tls_mode' => 'required',
    'smtp_ehlo_domain' => null,
    'smtp_timeout_ms' => 3000,

    // Extra names checked by ICU for visually similar spellings.
    'protected_domains' => [],

    // Add one list per exact domain. Subdomains need their own entries.
    // Available rules: lowercase, strip_plus, ignore_dots, ignore_dashes, ignore_underscores.
    // Use only transformations the provider treats as equivalent. Gmail and Googlemail are fixed.
    'domain_rules' => [
        // 'example.org' => ['lowercase', 'strip_plus'],
        // 'mail.example.net' => ['ignore_dots', 'ignore_dashes', 'ignore_underscores'],
    ],

    // Local exceptions and additions to the Composer-managed disposable domain list.
    'allowed_domains' => [],
    'blocked_domains' => [],
];

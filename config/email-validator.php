<?php

declare(strict_types=1);

return [
    // Default for safe_email fields in FormRequests using HasEmailValues. Choose 'string' or 'object'.
    'return_type' => 'string',

    // Set to env('EMAIL_VALIDATOR_FINGERPRINT_KEY') in your app for Email::fingerprint() and full casts.
    // Use a dedicated secret with at least 32 random bytes.
    'fingerprint_key' => null,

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
    // Only after recipient acceptance. The optional control recipient never affects validation.
    'check_smtp_catch_all' => false,
    // Cache conclusive results by domain for up to one day. Zero disables caching.
    'catch_all_cache_ttl' => 3600,
    // 'opportunistic' permits an unencrypted recipient only when STARTTLS is absent.
    'smtp_tls_mode' => 'required',
    'smtp_ehlo_domain' => null,
    'smtp_timeout_ms' => 3000,

    // Extra names checked by ICU for visually similar spellings.
    'protected_domains' => [],

    // Comparison keys only. Choose 'unicode' (full case folding and NFC), 'ascii' (A-Z
    // in addition to provider rules), or 'provider' (domain rules only). Preserve the
    // submitted local part for delivery. Review stored keys and fingerprints before switching.
    'local_part_case' => 'unicode',

    // Each entry replaces the built-in rules for one exact domain. Use [] to remove its rules.
    // Subdomains and custom domains hosted by the same provider need their own entries.
    // Available rules: lowercase, strip_plus, ignore_dots, ignore_dashes, ignore_underscores.
    // Use only transformations the provider treats as equivalent. Gmail and Googlemail are fixed.
    'domain_rules' => [
        // 'icloud.com' => ['lowercase'], // Keep +tags on this domain only.
        // 'example.org' => ['lowercase', 'strip_plus'],
        // 'mail.example.net' => ['ignore_dots', 'ignore_dashes', 'ignore_underscores'],
    ],

    // Local exceptions and additions to the Composer-managed disposable domain list.
    'allowed_domains' => [],
    'blocked_domains' => [],
];

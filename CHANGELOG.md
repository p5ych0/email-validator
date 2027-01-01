# Changelog

## [0.3.0](https://github.com/p5ych0/email-validator/releases/tag/v0.3.0) (2027-01-01)

- Add optional Laravel Boost guidelines and the `p5ych0-email-validator` skill for signup validation, failure reasons and duplicate detection.
- Keep validation behavior, comparison keys, fingerprints and runtime dependencies unchanged from 0.2.4.

## [0.2.4](https://github.com/p5ych0/email-validator/releases/tag/v0.2.4) (2027-01-01)

- Read a `safe_email` failure code from Laravel's `failed()`, an optional `:reason` message placeholder or a rejected FormRequest field's `emailResult()`. Keep generic messages by default.
- Check protected domain suffixes for ASCII lookalikes such as `gmaiI.com` and `0utlook.com` before DNS.
- Treat `tempmail.com` and its subdomains as disposable unless a local override applies.
- Accept separate scripts across `+` in addresses such as `jane+тест@ukr.net`. Preserve provider-specific alias rules. Check mixed number systems and invisible marks across the entire local part, including tags that a provider strips.
- Redact address, local-part and key arguments in package exception traces, including Laravel facade and Eloquent cast calls.

## [0.2.3](https://github.com/p5ych0/email-validator/releases/tag/v0.2.3) (2027-01-01)

- **Changed default.** The new `local_part_case` setting defaults to `unicode`. Review [the upgrade steps](https://github.com/p5ych0/email-validator/blob/v0.2.3/README.md#upgrading-to-023) before deploying. Recompute keys and stored fingerprints from originals and resolve collisions before updating indexes.
- Choose `unicode` for full case folding and canonical normalization, `ascii` for additional ASCII lowercasing or `provider` for domain rules alone. A legacy `lowercase_ascii_local_part` value maps to `ascii` when true and `provider` when false unless the new setting is explicit.
- Preserve the original local part for storage and SMTP. Cover Unicode equivalence, size limits, spoof checks and the IDNA path for `.укр` through DNS and SMTP.

## [0.2.2](https://github.com/p5ych0/email-validator/releases/tag/v0.2.2) (2027-01-01)

- Add the optional `lowercase_ascii_local_part` setting for account comparisons and fingerprints. It defaults to `false` and preserves the submitted address for delivery.
- Accept UTF-8 combining marks and symbols in unquoted local parts during parsing and SMTP recipient checks. Keep byte limits and reject invisible formatting characters.
- Resolve recipient-domain CNAMEs before using an implicit mail exchanger. Stop on cycles, limit alias lookups and reject address records owned by a different host for explicit MX targets.
- Keep existing configuration files. Before enabling [ASCII lowercasing](https://github.com/p5ych0/email-validator/blob/v0.2.2/README.md#case-insensitive-account-lookup-for-ascii), recompute comparison keys and fingerprints from original addresses and check for collisions.

## [0.2.1](https://github.com/p5ych0/email-validator/releases/tag/v0.2.1) (2027-01-01)

- Apply built-in comparison rules to 31 additional exact domains, including Outlook, iCloud, Fastmail and Yahoo. Preserve the submitted address for delivery.
- Keep Yahoo disposable nicknames and keywords intact. Keep the four Proton domains distinct and test the existing handling of dots, dashes, underscores, case and tags.
- Canonical addresses and fingerprints may change on upgrade. Recompute from originals and review collisions before enforcing uniqueness. See [provider rules and overrides](https://github.com/p5ych0/email-validator/blob/v0.2.1/README.md#canonical-addresses).

## [0.2.0](https://github.com/p5ych0/email-validator/releases/tag/v0.2.0) (2026-12-30)

- Keep strings as the default. Choose string or immutable Email values for individual FormRequest fields with HasEmailValues and access the original validation result without repeating network checks.
- Add local parsing and expose the submitted address, canonical address and optional keyed fingerprint on Email values.
- Add two-way and inbound-only Eloquent casts for original-only storage or atomic assignment of all three columns.
- Add opt-in SMTP catch-all metadata after acceptance of the original recipient. A control reply never changes validation. Cache conclusive observations by domain with a configurable lifetime.
- Cover form and JSON input, nested fields, translations, SQLite storage, cache failures and simulated SMTP sessions. See the [upgrade instructions](https://github.com/p5ych0/email-validator/blob/v0.2.0/README.md#installation) for the new Composer constraint.

## [0.1.2](https://github.com/p5ych0/email-validator/releases/tag/v0.1.2) (2026-12-30)

- Localize the Laravel `safe_email` message at validation time. Include English and Ukrainian while preserving application and field overrides.
- Provide translations for all 11 validation failure reasons without changing the codes returned by `reason()`.
- Add the `email-validator-translations` publish tag for application-specific messages and additional languages.

## [0.1.1](https://github.com/p5ych0/email-validator/releases/tag/v0.1.1) (2026-12-30)

- Use English for the default Laravel `safe_email` error. Applications can still override the message for each field.
- Document configuration publishing and exact-domain canonicalization rules with examples in the published config.
- Add regression tests for message overrides and Laravel configuration alongside built-in provider rules.

## [0.1.0](https://github.com/p5ych0/email-validator/releases/tag/v0.1.0) (2026-12-30)

Initial public release for PHP 8.4+ and Laravel 12 and 13.

- Choose checks per field with `safe_email` or per call with `check()` and `isValid()`.
- Validate syntax, IDNA domains and top-level domains. Detect Unicode lookalikes and disposable domains locally.
- Check DNS mail routes and opt into SMTP greeting or recipient checks. An inconclusive recipient check allows registration.
- Normalize Gmail, Googlemail and Proton Mail aliases. Add rules for other providers by domain.
- Generate keyed HMAC-SHA-256 fingerprints from canonical addresses. The default output is 32 lowercase hexadecimal characters.

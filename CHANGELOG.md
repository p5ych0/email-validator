# Changelog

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

# Changelog

## [0.1.0](https://github.com/p5ych0/email-validator/releases/tag/v0.1.0) (2026-12-30)

Initial public release for PHP 8.4+ and Laravel 12 and 13.

- Choose checks per field with `safe_email` or per call with `check()` and `isValid()`.
- Validate syntax, IDNA domains and top-level domains. Detect Unicode lookalikes and disposable domains locally.
- Check DNS mail routes and opt into SMTP greeting or recipient checks. An inconclusive recipient check allows registration.
- Normalize Gmail, Googlemail and Proton Mail aliases. Add rules for other providers by domain.
- Generate keyed HMAC-SHA-256 fingerprints from canonical addresses. The default output is 32 lowercase hexadecimal characters.

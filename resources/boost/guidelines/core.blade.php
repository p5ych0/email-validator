## Laravel Email Validator

Use `p5ych0/email-validator` for signup validation and duplicate detection. Activate the `p5ych0-email-validator` skill when working on `safe_email`, typed FormRequest fields or comparison keys.

- Use `['bail', 'required', 'string', 'safe_email']` for the application's configured checks. Explicit check names replace that selection. Use `safe_email:tld,spoof,disposable` for local checks without DNS or SMTP.
- To get an Email object, use `HasEmailValues` on the FormRequest with `safe_email:object` and read `$email = $request->validated('email')`. The default result is a string.
- Keep `$email->original()` for delivery. Compare `$email->canonical()` or a keyed fingerprint to flag possible duplicates. Verify mailbox ownership before linking accounts.

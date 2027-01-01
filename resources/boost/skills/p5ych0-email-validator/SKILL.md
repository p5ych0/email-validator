---
name: p5ych0-email-validator
description: Use when adding safe_email rules to Laravel forms, reading validation failures, or detecting duplicate signups with p5ych0/email-validator.
---

# Validate a signup address once

Check the application's existing rules and `config/email-validator.php` first. Plain `safe_email` follows the configured policy, which includes DNS by default. SMTP requires explicit opt-in.

For a local-only registration form, use the following FormRequest. Syntax always runs. Naming checks replaces the configured selection. Use `safe_email:object` to retain the configured checks.

```php
use Illuminate\Foundation\Http\FormRequest;
use P5ych0\EmailValidator\HasEmailValues;

final class RegisterRequest extends FormRequest
{
    use HasEmailValues;

    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'safe_email:object,tld,spoof,disposable'],
        ];
    }
}
```

After successful validation, `$email = $request->validated('email')` returns a `P5ych0\EmailValidator\Email`. This requires `HasEmailValues` on the FormRequest. `$request->input('email')` and ordinary `$request->validate()` keep strings.

- Send verification mail to `$email->original()`. Use `$email->canonical()` only for comparisons. A matching key alone never authorizes an account merge.
- Before calling `$email->fingerprint()`, configure `fingerprint_key` with a dedicated, stable secret of at least 32 bytes. Review collisions before changing the key or `local_part_case` and recompute fingerprints from stored originals.
- In the FormRequest's `failedValidation()`, read `$this->emailResult('email')?->reason()`. For a Laravel validator, use `$validator->failed()['email']['SafeEmail']['reason'] ?? null`. Reuse that result to avoid repeating network checks.

Test with local rules. Under the default comparison policy, `Jane.Doe+trial@gmail.com` and `janedoe@gmail.com` share a key but keep separate originals. On `example.org`, the dot in `jane.doe` must remain significant. Assert that `jane@tempmail.com` fails with `disposable` when that check is enabled.

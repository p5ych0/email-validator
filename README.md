# Laravel Email Validator

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-555b94)](https://www.php.net/)
[![Laravel 12 and 13](https://img.shields.io/badge/Laravel-12%20%7C%2013-d54432)](https://laravel.com/)
[![License MIT](https://img.shields.io/badge/license-MIT-28755e)](LICENSE)

[`p5ych0/email-validator`](https://packagist.org/packages/p5ych0/email-validator) validates signup addresses in Laravel and standalone PHP. **Keep the original address for delivery** and use a separate, provider-specific key to spot repeat signups.

```bash
composer require "p5ych0/email-validator:^0.3.0"
```

**New in 0.3.0**. [Laravel Boost](#laravel-boost) can now guide your coding agent through validating a signup, preserving the delivery address and comparing aliases.

**Upgrading from before 0.2.3?** The default comparison mode is now `unicode`. [Check stored keys and fingerprints](#upgrading-to-023) before switching.

## Four addresses, three comparison keys

```text
jane.doe@gmail.com       => janedoe@gmail.com
janedoe+trial@gmail.com  => janedoe@gmail.com
jane.doe@example.org     => jane.doe@example.org
janedoe@example.org      => janedoe@example.org
```

Gmail ignores dots and `+tags`. On a company domain, a dot can distinguish two mailboxes. The validator preserves both spellings on `example.org` by default. [Run this example locally](#run-the-four-address-example) or explore [provider rules for Outlook, Yahoo, iCloud, Fastmail and more](#canonical-addresses).

A matching key flags a possible repeat signup. Verify mailbox ownership before granting a trial, linking accounts or changing access.

## Quick start

In Laravel, check syntax, top-level domains, Unicode lookalikes and disposable email domains locally.

```php
$request->validate([
    'email' => ['required', 'string', 'safe_email:tld,spoof,disposable'],
]);
```

Use plain `safe_email` to include DNS and MX checks with the default configuration. SMTP is off by default. [Choose checks per field](#choose-checks-per-validation), [get an Email object in a FormRequest](#strings-and-email-objects-in-a-formrequest), [store both addresses with Eloquent](#eloquent-casts) or inspect the optional [catch-all signal](#catch-all-status).

### Run the four-address example

After installing the package, save this as `demo.php` next to `vendor/` and run `php demo.php`. No Laravel application or network connection is needed to run it.

```php
<?php

use P5ych0\EmailValidator\EmailValidator;

require __DIR__ . '/vendor/autoload.php';

$validator = new EmailValidator();
$addresses = [
    'jane.doe@gmail.com',
    'janedoe+trial@gmail.com',
    'jane.doe@example.org',
    'janedoe@example.org',
];

foreach ($addresses as $address) {
    $email = $validator->parse($address);
    printf("%-24s => %s\n", $email->original(), $email->canonical());
}
```

`parse()` checks syntax and lookalikes locally and returns an `Email` object. It skips disposable-domain, TLD, DNS and SMTP checks. Use [`check()`](#choose-checks-per-validation) to apply your registration policy.

### Check an address in PHP

To get the canonical address or a failure reason, call the validator directly.

```php
use P5ych0\EmailValidator\EmailValidator;

$validator = new EmailValidator(['check_dns' => false]);
$result = $validator->check('Jane.Doe+promo@googlemail.com');

$result->isValid();    // true
$result->canonical();  // janedoe@gmail.com
$result->reason();     // null
```

## Installation

Requires PHP 8.4 or later in the 8.x series and the `intl`, `mbstring`, `filter` and `hash` extensions. Supports Laravel 12 and 13. Enable `openssl` for SMTP with STARTTLS.

```bash
composer require "p5ych0/email-validator:^0.3.0"
```

If your constraint allows 0.3.0, run `composer update p5ych0/email-validator`. A `^0.2` constraint excludes 0.3.0. Use the `require` command above to switch. Upgrading from 0.2.4 keeps all validation defaults, comparison keys and fingerprints unchanged.

Coming from before 0.2.4? Review existing addresses against the [stricter spoof checks](#lookalikes-and-multilingual-tags). Local parsing, fingerprinting and Eloquent casts can reject newly flagged lookalikes. The disposable-domain policy applies only when the disposable check runs. For versions before 0.2.3, review the [Unicode migration steps](#upgrading-to-023) first.

To install the tagged release directly from GitHub, register the repository before running the command above.

```bash
composer config repositories.p5ych0-email-validator vcs https://github.com/p5ych0/email-validator.git
```

Laravel discovers the service provider, the `EmailValidator` facade and the `safe_email` rule. If discovery is disabled, register `P5ych0\EmailValidator\EmailValidationServiceProvider::class` in `bootstrap/providers.php`. The package has no migrations.

### Laravel Boost

In applications that support [Laravel Boost](https://laravel.com/docs/13.x/boost), the package includes optional [guidelines](resources/boost/guidelines/core.blade.php) and the [`p5ych0-email-validator` skill](resources/boost/skills/p5ych0-email-validator/SKILL.md). Validation works independently of Boost.

For a new Boost setup, run these commands in your Laravel application after installing the validator.

```bash
composer require laravel/boost --dev
php artisan boost:install
```

If Boost is already configured, run `php artisan boost:update --discover` when `php artisan help boost:update` lists that option. On versions with automatic discovery, run `php artisan boost:update` interactively. Select the package guidelines and skill when prompted.

Try this prompt with your coding agent.

> Use p5ych0-email-validator to validate signup emails in my FormRequest without network calls. Keep the original for verification mail. Add tests showing that Gmail aliases share a comparison key while dots on example.org stay significant.

### Publish the configuration

Run this command in your Laravel application to customize the defaults.

```bash
php artisan vendor:publish --tag=email-validator-config
```

Edit `config/email-validator.php` in the application. Repeating the command skips an existing file. Using `--force` replaces your settings with the package defaults. If you cache configuration, rebuild it with `php artisan config:cache` after editing and restart long-running workers.

See [custom domain rules](#custom-domain-rules) for examples. Standalone PHP callers can pass the same settings to `new EmailValidator($config)`.

### Upgrading to 0.2.3

**The default changed.** Without an explicit setting, `Іван@example.org` and `іван@example.org` now share one comparison key. This can change lookups, fingerprints and unique indexes even on domains without provider rules.

1. Choose [a case mode](#local-part-case) before deploying. To keep the 0.2.2 comparison policy, use `provider` for the previous default or `ascii` if you enabled ASCII lowercasing. Existing `lowercase_ascii_local_part` settings still map `false` to `provider` and `true` to `ascii`, including published Laravel configs. An explicit `local_part_case` takes precedence. Remove the legacy key when migrating.
2. Recompute candidate keys and any fingerprints from the stored originals with the chosen settings and the existing secret. Review collisions and rejected addresses before writing. Never merge accounts automatically or reconstruct an original from a key.
3. Switch stored keys, indexes and lookup code together. Refresh Laravel's configuration cache and restart long-running workers. If upgrading from 0.2.0, also review the [provider changes](#canonical-addresses).

## Validate in Laravel

The `safe_email` rule uses the [active Laravel locale](#localized-validation-messages). Laravel substitutes the field name for `:attribute`. To override the message for a single field, provide a custom message as shown below.

```php
use P5ych0\EmailValidator\EmailValidator;

$data = $request->validate([
    'email' => ['bail', 'required', 'string', 'safe_email'],
], [
    'email.safe_email' => 'Please check your email address.',
]);

$original = $data['email'];
$canonical = app(EmailValidator::class)->canonicalize($original);
```

### Read the reason from safe_email

Read the [failure code](#validation-order-and-failure-reasons) from the same Laravel validator that ran the rule. For a `ValidationException`, use `$e->validator`. This avoids a second DNS lookup or SMTP probe.

```php
use Illuminate\Support\Facades\Validator;

$validator = Validator::make(
    ['email' => 'jane@tempmail.com'],
    ['email' => 'bail|required|string|safe_email:tld,spoof,disposable'],
);

if ($validator->fails()) {
    $reason = $validator->failed()['email']['SafeEmail']['reason'] ?? null; // disposable
}
```

Use the concrete field name for arrays, such as `contacts.0.email`. A missing reason means `safe_email` did not reject that field. For example, `required` might have failed first. Laravel keeps the positional rule parameters and adds the named `reason` entry on failure.

The default [localized message](#localized-validation-messages) stays generic. To send a machine-readable code to a trusted client, pass `['email.safe_email' => ':reason']` as the third argument to `Validator::make()`.

For applications using `check()` directly, the result also indicates whether the failure is temporary. Choose one validation path per request.

```php
use Illuminate\Validation\ValidationException;
use P5ych0\EmailValidator\EmailValidator;

$data = $request->validate(['email' => ['required', 'string']]);
$result = app(EmailValidator::class)->check($data['email']);

if ($result->isRetryable()) {
    return response()->json(['message' => 'Please try again later.'], 503);
}

if (!$result->isValid()) {
    throw ValidationException::withMessages(['email' => 'Please check your email address.']);
}

$canonical = $result->canonical();
```

`isValid($email)` returns a boolean. On a successful result `reason()` returns `null`. On failure `canonical()` returns `null`.

## Strings and Email objects in a FormRequest

Strings are the default. Add `HasEmailValues` to a Laravel `FormRequest` to choose the return type per field and access the result of the same validation.

```php
use Illuminate\Foundation\Http\FormRequest;
use P5ych0\EmailValidator\HasEmailValues;

final class RegisterRequest extends FormRequest
{
    use HasEmailValues;

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'safe_email:object'],
            'backup' => ['nullable', 'string', 'safe_email:string'],
            'contacts.*.email' => ['required', 'safe_email:object,tld,spoof,disposable'],
        ];
    }
}
```

In a controller receiving this request, all three accessors return the same immutable `P5ych0\EmailValidator\Email` for the main address.

```php
$email = $request->validated('email');
$email === $request->email;            // true
$email === $request->safe()['email'];  // true

$email->original();   // Jane.Doe+promo@googlemail.com
$email->canonical();  // janedoe@gmail.com
(string) $email;      // Jane.Doe+promo@googlemail.com

$result = $request->emailResult('email');
$result->recipientStatus();
$result->catchAllStatus();
```

- `safe_email:object` and `safe_email:string` keep the configured checks. Adding check names replaces the check list for that field. Use only one type modifier.
- Plain `safe_email` uses `'return_type' => 'string'`. Change it to `'object'` in the package configuration to switch the default for requests using this trait. An explicit field type wins.
- A nested value is available through `$request->validated('contacts.0.email')`. Read its status with `$request->emailResult('contacts.0.email')`. Missing, excluded and skipped nullable fields have no result.
- `emailResult()` also works for string fields. In `failedValidation()`, use `$this->emailResult('email')?->reason()` to read a rejection without another network request. A failed request exposes only rejected results. It never projects accepted fields as objects.
- The trait projects values after successful validation. Laravel rules see the submitted strings. `input()`, `all()`, ordinary `$request->validate()` and `Validator::make()` keep their native data types. String and JSON conversion of an `Email` return only the submitted address.

### Standalone PHP and local parsing

```php
use P5ych0\EmailValidator\EmailValidator;

$validator = new EmailValidator(['check_dns' => false]);
$result = $validator->check('Jane.Doe+promo@googlemail.com');
$email = $result->email(); // Email on success, null on failure

$local = $validator->parse('Jane.Doe+promo@googlemail.com');
```

Use `parse()` for local syntax, spoof checks and canonicalization. Invalid input raises `EmailValidationException`. Parsing skips TLD, disposable, DNS and SMTP checks. Use `check()` to apply a registration policy. An `Email` alone provides no evidence of mailbox ownership.

### Exception traces

The package marks address, local-part and key arguments with PHP's [`SensitiveParameter`](https://www.php.net/manual/en/class.sensitiveparameter.php) to redact them in package stack frames. Domain names can still appear. Application code, other libraries and explicit request logs can expose the original address. Keep [`zend.exception_ignore_args`](https://www.php.net/manual/en/ini.core.php#ini.zend.exception-ignore-args) enabled in production and avoid logging submitted addresses or complete validation payloads.

### Configure the fingerprint key

The default `fingerprint_key` is `null`. To enable `$email->fingerprint()` and full Eloquent writes, add this entry to the application's published `config/email-validator.php`.

```php
'fingerprint_key' => env('EMAIL_VALIDATOR_FINGERPRINT_KEY'),
```

Generate a dedicated secret once, for example with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Save the output as `EMAIL_VALIDATOR_FINGERPRINT_KEY` in your secret store and keep it consistent across processes. The package uses its literal bytes. Standalone callers can pass `fingerprint_key` to the constructor. A configured key must contain at least 32 bytes. Each value object holds only the resulting digest and the addresses.

Without a key, validation and original-only storage work as usual. Calling `$email->fingerprint()` without a digest raises `LogicException`. This also applies when a relaxed check accepted an address whose canonical form fails strict local checks. The validator's [fingerprint method](#fingerprints) accepts an explicit key or uses the configured one.

## Eloquent casts

Choose a cast in the model's `casts()` method. Both accept a string, an `Email` or `null`. The default mode stores the original address in the model attribute's own text column.

```php
use P5ych0\EmailValidator\Casts\EmailCast;
use P5ych0\EmailValidator\Casts\EmailInboundCast;

protected function casts(): array
{
    return [
        'email' => EmailCast::class . ':full',
        'contact' => EmailInboundCast::class,
    ];
}

protected $hidden = ['email_canonical', 'email_fingerprint'];
```

`EmailCast` returns an `Email` when reading a non-null value. Its array and JSON representation is the original address. `EmailInboundCast` leaves reads as strings, which is useful for existing Laravel integrations expecting a string. Either cast accepts the same storage modes.

- No suffix or `:original` writes one column.
- `:full` writes the original, canonical and fingerprint columns together. For `email`, these are `email`, `email_canonical` and `email_fingerprint`.
- `:full,normalized_email,email_hash` chooses the two derived column names. Setting the attribute to `null` clears all columns in the selected mode.

```php
$user->email = $request->validated('email');
$user->save();
```

Create the columns in your own migration before enabling full mode. Use text columns for the original and canonical forms and allow enough space for the [configured fingerprint length](#supported-formats-and-lengths). Keep derived columns out of mass assignment and hide them from public responses. The casts reparse the original locally using the application's policy and key. They never make network requests. Loading a model does not rewrite stored values. Bulk query updates bypass model casts.

## Localized validation messages

The package includes English (`en`) and Ukrainian (`uk`). Both work without publishing files. Set the application locale in Laravel or switch it for a request before validation.

```php
use Illuminate\Support\Facades\App;

App::setLocale('uk');
$request->validate(['email' => ['required', 'safe_email']]);
```

The rule resolves its message when validation fails. Laravel's inline messages and application validation translations take priority. If the package translation is missing, the rule tries the configured fallback locale and finally English.

### Customize translations

To copy the bundled messages into your application, run the following command.

```bash
php artisan vendor:publish --tag=email-validator-translations
```

Edit `lang/vendor/email-validator/{locale}/validation.php`. To add another language, create the same file for that locale. You can override just the keys you need. Publishing again skips existing files unless you pass `--force`. The configuration has a separate [publish tag](#publish-the-configuration).

### Translate a failure reason

For a more specific explanation, translate the stable code from [`safe_email`](#read-the-reason-from-safe_email) or the result of a direct `check()` call.

```php
$reason = $result->reason(); // From an existing check() result
if ($reason !== null) {
    $message = __('email-validator::validation.reasons.' . $reason);
}
```

In standalone PHP, use your application's translator or load a bundled catalog directly. The [English catalog](lang/en/validation.php) lists every reason key.

```php
use Composer\InstalledVersions;

$path = InstalledVersions::getInstallPath('p5ych0/email-validator');
$catalog = require $path . '/lang/uk/validation.php';
$reason = $result->reason();
$message = $reason === null ? null : $catalog['reasons'][$reason];
```

Reason codes, SMTP statuses and developer exceptions do not change with the locale.

## Choose checks per validation

A plain `safe_email` rule uses the configured defaults. Add a comma-separated list to choose the checks for one field.

```php
$request->validate([
    'contact' => ['required', 'string', 'safe_email:syntax'],
    'email' => ['required', 'string', 'safe_email:tld,spoof,disposable,dns'],
]);
```

The same selection works with `check()` and `isValid()`. Use strings or the `Check` enum.

```php
use P5ych0\EmailValidator\Check;
use P5ych0\EmailValidator\EmailValidator;

$validator = app(EmailValidator::class);
$result = $validator->check($email, checks: ['tld', 'spoof', 'disposable']);
$valid = $validator->isValid($email, checks: [Check::Tld, Check::Spoof, Check::Disposable]);
```

Each call above runs locally. The selection applies to that call only, including when using the Laravel singleton or facade. Choose the list in application code. Never let registration requests choose which checks to skip.

- Omit `checks` or use `null` for the configured defaults. An explicit list replaces those defaults. Names are case-insensitive and duplicates run once.
- `safe_email:syntax`, `checks: ['syntax']` and `checks: []` run only the mandatory checks. Address syntax, length, IDNA processing, provider syntax and canonicalization always apply.
- `tld`, `spoof` and `disposable` select local checks independently of their defaults. An explicit list skips any of these checks that it omits.
- `dns` checks mail routing. It never enables SMTP on its own.
- `smtp` includes DNS and checks the server greeting and EHLO. It sends no recipient address.
- `smtp_recipient` includes DNS and SMTP and requests a recipient check for the original address. An `unknown` recipient status allows registration.

Each network stage requires its configuration flag. For example, `smtp_recipient` requires `check_dns`, `check_smtp` and `check_smtp_recipient` to be enabled. Missing permissions, unknown names and malformed lists raise `InvalidArgumentException` before network access.

`canonicalize()` and `fingerprint()` always apply spoof protection. A successful validation that skipped `spoof` can still produce an address that these methods reject.

## Canonical addresses

Email canonicalization maps possible aliases to a comparison key. Keep that key separate from the address used to send mail. The receiving host defines what the local part means, including dots, tags and hyphens ([RFC 5321 §2.3.11](https://www.rfc-editor.org/rfc/rfc5321.html#section-2.3.11)).

`canonicalize()` checks syntax and suspicious characters locally. It runs independently of TLD and disposable-domain lists, DNS and SMTP. Invalid input raises `P5ych0\EmailValidator\Exception\EmailValidationException` or a subclass.

```php
$validator->canonicalize('Jane.Doe+promo@googlemail.com'); // janedoe@gmail.com
$validator->canonicalize('Jane.Doe+promo@company.org');    // jane.doe+promo@company.org
$validator->canonicalize('J_ane-D.oe+promo@proton.me');    // janedoe@proton.me
$validator->canonicalize('Jane.Doe+promo@outlook.com');   // jane.doe@outlook.com
$validator->canonicalize('Jane.Doe+promo@icloud.com');    // jane.doe@icloud.com
$validator->canonicalize('Jane.Doe+promo@fastmail.fm');   // jane.doe@fastmail.fm
$validator->canonicalize('Jane.Doe-shop@yahoo.com');      // jane.doe-shop@yahoo.com
$validator->canonicalize('info@bücher.de');               // info@xn--bcher-kva.de
$validator->canonicalize('Іван@пошта.укр');               // іван@xn--80a1acn3a.xn--j1amh
```

The validator converts international domains to lowercase ASCII with IDNA before TLD checks, provider matching, disposable lists and DNS. For example, [`.укр`](https://www.iana.org/domains/root/db/xn--j1amh.html) becomes `.xn--j1amh`. With SMTPUTF8, the recipient above is `Іван@xn--80a1acn3a.xn--j1amh`. The local part keeps its original bytes. `Email::original()` returns the entire submitted address, including the Unicode domain.

Rules match the **exact domain**. Only `googlemail.com` maps to another domain for comparison. DNS and SMTP still use the submitted domain. Removing a tag drops the first `+` and everything after it. The list below describes provider rules before the [application's case policy](#local-part-case).

- **Gmail** (`gmail.com`, `googlemail.com`) lowercases the local part, removes tags and dots, and uses `gmail.com`.
- **Proton Mail** (`proton.me`, `protonmail.com`, `protonmail.ch`, `pm.me`) lowercases and removes tags, dots, hyphens and underscores. Each domain keeps its own key.
- **Outlook** (`outlook.com`, `hotmail.com`, `live.com`, `msn.com`), **Fastmail** (domains below) and **Mailbox** (`mailbox.org`) lowercase and remove tags. Dots, hyphens and underscores stay significant.
- **iCloud** (`icloud.com`, `me.com`, `mac.com`) follows the same comparison policy as Outlook. Apple does not document plus addressing as a delivery guarantee. To keep tags, override the relevant domain with `['lowercase']`. Apple private relay addresses keep their original local part.
- **HEY** (`hey.com`) and **Runbox** (`runbox.com`) remove tags and preserve case.
- **Yahoo** (`yahoo.com`, `yahoo.co.uk`, `yahoo.fr`, `myyahoo.com`, `ymail.com`, `rocketmail.com`), **AOL** (`aol.com`) and **GMX** (`gmx.de`) lowercase only. A Yahoo disposable address uses a chosen nickname and a keyword. Removing `-shop` from `jane-shop@yahoo.com` could point to someone else's mailbox. Keep both hyphens and plus signs.

The Fastmail rule covers `fastmail.ca`, `fastmail.cn`, `fastmail.com`, `fastmail.com.au`, `fastmail.fm`, `fastmail.im`, `fastmail.in`, `fastmail.jp`, `fastmail.mx`, `fastmail.net`, `fastmail.org`, `fastmail.to` and `fastmail.tw`. It does not rewrite subdomain addresses.

All other domains retain tags and punctuation. The case mode still applies. Subdomains, MX records and hosting providers never select a policy. A comparison key alone cannot establish mailbox ownership.

**Upgrading from 0.2.0** can change canonical addresses and fingerprints for the newly covered domains. Recompute from the original addresses, check for collisions before updating unique indexes and resolve conflicts without automatically merging accounts.

### Local part case

SMTP preserves case before `@` and ignores case in the domain. A receiving server can distinguish `Jane` from `jane`, although relying on that distinction is discouraged ([RFC 5321 §2.4](https://www.rfc-editor.org/rfc/rfc5321.html#section-2.4)). A website cannot infer whether both mailboxes belong to one person ([RFC 6943 §3.4](https://www.rfc-editor.org/rfc/rfc6943.html#section-3.4)).

Set `local_part_case` in the [published configuration](#publish-the-configuration) or constructor. Use one of these three strings.

- **`unicode` (default)** applies full Unicode case folding with canonical normalization on every domain. `MÜLLER` becomes `müller`, `Іван` becomes `іван` and both `Straße` and `STRASSE` become `strasse`.
- **`ascii`** lowercases ASCII A-Z in addition to the provider rules. On `example.org`, `MÜLLER` becomes `mÜller` and `Іван` stays `Іван`.
- **`provider`** applies only the provider rules. On `example.org`, `Jane` and `jane` stay distinct.

```php
$validator = new EmailValidator(['local_part_case' => 'unicode']);
$email = $validator->parse('Іван@example.org');

$email->original();                               // Іван@example.org
$email->canonical();                              // іван@example.org
$validator->canonicalize('ІВАН@example.org');     // іван@example.org
$validator->canonicalize('J.D+Tag@example.org'); // j.d+tag@example.org
```

Every mode keeps the provider's tag and punctuation rules. In `unicode` mode, full folding replaces provider lowercasing. The validator decomposes the local part to NFD, applies `MB_CASE_FOLD` and stores the canonically equivalent NFC form for compact keys ([Unicode D145](https://www.unicode.org/versions/Unicode17.0.0/core-spec/chapter-3/#G53523)). Composed and decomposed accents match. Accents remain significant. This policy does not transliterate between scripts.

The original and the resulting key must both pass [syntax and byte limits](#mailbox-syntax-and-size-limits). A key that grows beyond 64 local bytes or 254 total bytes fails validation without truncation. With spoof checking enabled, Unicode mode also checks the folded local part.

**Delivery.** Use `check()` to apply the signup checks. If your application requires a fingerprint before sending, [configure a key](#configure-the-fingerprint-key) and [save the original, canonical value and fingerprint together](#eloquent-casts). Queue mail only after the write commits. Use the stored original for delivery and the verified address on file for account recovery. A failed check, unavailable fingerprint or failed write should stop that workflow. The package never sends a message.

### Custom domain rules

Add entries to `domain_rules` in the [published configuration](#publish-the-configuration). Each key matches one exact domain, after lowercasing and IDNA conversion. Configure subdomains separately.

```php
'domain_rules' => [
    'example.org' => ['lowercase', 'strip_plus'],
    'mail.example.net' => ['ignore_dots', 'ignore_dashes', 'ignore_underscores'],
],
```

With these settings and the default `unicode` mode, the same local part produces different comparison keys.

```php
$validator->canonicalize('Jane.Doe+news@example.org');      // jane.doe@example.org
$validator->canonicalize('Jane.Doe+news@sub.example.org');  // jane.doe+news@sub.example.org
$validator->canonicalize('Jane.Doe+news@mail.example.net'); // janedoe+news@mail.example.net
```

- `strip_plus` removes the first `+` and everything after it.
- `ignore_dots`, `ignore_dashes` and `ignore_underscores` remove `.`, `-` and `_` respectively.
- `lowercase` uses Unicode lowercase mapping in `provider` and `ascii` modes. The `unicode` mode already folds case on all domains, including empty overrides.

Only enable provider transformations when the provider delivers the variants to the same mailbox. Each entry replaces the provider rules for that domain. For example, `'icloud.com' => []` disables the iCloud rule without changing `me.com` or `mac.com`. Gmail and Googlemail have a fixed policy and reject overrides. Review existing canonical addresses and fingerprints before changing a rule.

## Fingerprints

`fingerprint()` accepts an **already canonical** address and a dedicated key of at least 32 bytes. It checks the input against the active canonicalization policy and requires byte-for-byte equality. Passing `Jane.Doe+promo@googlemail.com` directly raises `InvalidArgumentException`. A short key raises the same exception. Malformed or suspicious addresses raise `EmailValidationException`. No network access is involved.

By default `fingerprint()` returns a PHP `string` of **32 lowercase hexadecimal characters**. Set the output format and character count in `config/email-validator.php`, or pass the same options to the constructor.

```php
return [
    'fingerprint_format' => 'hex',
    'fingerprint_length' => 32,
];
```

The algorithm stays HMAC-SHA-256. The package takes the leading bytes of the digest and encodes them in the requested format. The configured length counts characters in the returned string. At 32 characters, hex encodes 16 bytes and Base64URL encodes 24 bytes.

This example uses a public, 32-byte ASCII test key. Pass the characters literally, without hex decoding.

```php
use P5ych0\EmailValidator\EmailValidator;

$validator = new EmailValidator();
$canonical = $validator->canonicalize('Jane.Doe+promo@googlemail.com');
$key = '0123456789abcdef0123456789abcdef'; // Example only

$validator->fingerprint($canonical, $key);
// c262e6a69656c785042642a12b70b77d

$url = new EmailValidator(['fingerprint_format' => 'base64url']);
$url->fingerprint($canonical, $key);
// wmLmppZWx4UEJkKhK3C3fZT_1YVkCUFy
```

### Supported formats and lengths

The package supports 16 through 32 whole digest bytes. Format names are case-insensitive. Supply the character count as an integer.

- `hex` supports even lengths from 32 through 64. The default matches `^[0-9a-f]{32}$`.
- `base64url` uses `A-Z`, `a-z`, `0-9`, `-` and `_` without `=` padding. Supported lengths are 22 through 43 except 25, 29, 33, 37 and 41. Use case-sensitive comparisons and a case-sensitive database index.

The validator throws `InvalidArgumentException` at construction for unsupported formats, non-integer lengths or lengths that cannot encode the allowed number of whole bytes. See [HMAC truncation](https://www.rfc-editor.org/rfc/rfc2104.html#section-5) and [Base64URL encoding](https://www.rfc-editor.org/rfc/rfc4648.html#section-5).

### Changing fingerprint settings

Set `fingerprint_format` to `hex` and `fingerprint_length` to `64` to keep the full digest. With the same canonical address and key, the default value equals the first 32 characters of that hex string. A change of format or length changes the lookup key. Update stored fingerprints and their indexes consistently before switching readers. Check for duplicate values before enforcing a unique index. Clear or rebuild Laravel's configuration cache and restart long-running workers after configuration changes.

For production, generate a dedicated key once with `random_bytes(32)`, store it in a secret manager and reuse it for every comparison. Rotating the key requires recomputing stored fingerprints. If you skipped `spoof` during validation, `fingerprint()` may still reject a suspicious canonical address.

For strict uniqueness, enforce a bytewise unique constraint on the canonical address, for example PostgreSQL `text COLLATE "C"` or MySQL `VARBINARY(254)`. For one bonus per campaign, use `UNIQUE (campaign_id, email_canonical)`. Handle concurrent inserts at the database boundary. No fixed-length digest, including MD5 or HMAC-SHA-256, guarantees uniqueness. If using a digest for lookup, compare the canonical strings on a match. A matching fingerprint alone never proves account ownership.

## Validation order and failure reasons

Selected checks run in the order below, regardless of the order in the list. Validation stops at the first failure.

1. `invalid_address` or `invalid_domain` covers [unsupported syntax, invalid IDNA and length limits](#mailbox-syntax-and-size-limits).
2. `unknown_tld` rejects unknown top-level domains such as `.con` before loading the disposable list or performing network I/O.
3. `suspicious` flags possible impersonation. ICU checks the local part and domain labels, including decoded Punycode. Lookalike checks include Gmail, Googlemail, Proton, Outlook, Hotmail, iCloud, Yahoo and additional protected domains. False positives and missed impersonations are possible.
4. `disposable` indicates a match on a domain or parent domain at a label boundary. The list can be incomplete.
5. `null_mx` means the domain explicitly declines mail. `no_mail` means no usable mail route was found. `dns_temporary` means resolution failed or a [DNS lookup limit](#mail-routing) prevented a decision.
6. With the greeting check alone, `smtp_no_public_route` means all candidate addresses were excluded by the IP policy. `smtp_unavailable` means the greeting or EHLO exchange could not be confirmed.
7. With the recipient check enabled, only an explicit negative mailbox response at the recipient stage yields `recipient_rejected`. An inconclusive SMTP result allows registration.

Only `dns_temporary` and `smtp_unavailable` set `isRetryable()` to `true`.

### Lookalikes and multilingual tags

With `spoof` enabled, ICU checks each decoded domain label separately, including subdomains. Mixing Latin and Cyrillic within one label, as in `gmaіІ.com` (Cyrillic `і` and `І`) or `оutloоk.com` (two Cyrillic `о` letters), returns `suspicious` before DNS. The same applies to `xn--gma-lhda.com` and `xn--utlok-iyee.com`. This check also covers domains outside the protected list. Different labels can use different scripts, as in `пошта.com` and `mail.пошта.укр`.

The spoof check compares protected domain names and their subdomains after IDNA conversion. It also checks ASCII lookalikes in the groups `i/l/1` and `o/0`. For example, `gmaiI.com` (capital I) becomes `gmaii.com` and both spellings fail with `suspicious`, as does `0utlook.com`. These comparisons never rewrite the destination or the canonical key.

Built-in names take priority over additions to `protected_domains`. If two protected names of the same depth look alike, the first one takes priority. Adding `gmaii.com` cannot block `gmail.com` or exempt `gmaii.com` from checks.

The name and each `+` tag can use different scripts. For example, `jane+тест@ukr.net` passes local checks and retains its tag. ICU still checks for suspicious script mixing within each part, mixed number systems and invisible marks. Only a [provider rule](#canonical-addresses) can strip a tag from the key.

### Mailbox syntax and size limits

The signup rule accepts one unquoted mailbox with a fully qualified DNS name. [RFC 5321 §4.1.2](https://www.rfc-editor.org/rfc/rfc5321.html#section-4.1.2) permits quoted local parts such as `"a b"@example.org` and recommends avoiding mailboxes that require quoting. This package deliberately rejects them, along with display names, comments, whitespace and IP literals.

The parser accepts UTF-8 letters, combining marks and symbols in [unquoted atoms](https://www.rfc-editor.org/rfc/rfc5322.html#section-3.2.3). It preserves composed and decomposed spellings in the original. Each dot-separated atom must start with a base character. The signup policy excludes Unicode separators, controls, format characters, private-use and unassigned code points, default-ignorable characters and the blank Braille pattern (`U+2800`).

[RFC 6531 §3.2](https://www.rfc-editor.org/rfc/rfc6531.html#section-3.2) covers SMTPUTF8 transport and [§3.3](https://www.rfc-editor.org/rfc/rfc6531.html#section-3.3) extends mailbox syntax. [RFC 6532 §3.1](https://www.rfc-editor.org/rfc/rfc6532.html#section-3.1) defines UTF-8 characters for message headers and [§3.2](https://www.rfc-editor.org/rfc/rfc6532.html#section-3.2) extends header syntax.

The package applies the [SMTP size limits in RFC 5321 §4.5.3.1](https://www.rfc-editor.org/rfc/rfc5321.html#section-4.5.3.1) in bytes after converting the domain to ASCII with IDNA.

- The local part may use up to **64 UTF-8 bytes**. For example, 32 copies of `я` use all 64 bytes.
- SMTP specifies **255 bytes** for the domain. DNS also limits the wire name to 255 bytes including label lengths and the root, leaving **253 bytes** in dotted text without a trailing dot. Each label has a 63-byte limit ([RFC 1035 §3.1](https://www.rfc-editor.org/rfc/rfc1035.html#section-3.1)).
- A path such as `<user@example.org>` has a **256-byte** limit including the angle brackets. That leaves **254 bytes** for the address including `@`. With a one-byte local part the domain can occupy at most 252 bytes.

### Mail routing

With DNS checks enabled, the resolver follows up to eight CNAME redirects on the recipient domain and considers up to three distinct MX hosts in preference order. Only an empty MX answer for the resolved name permits an implicit MX using its A or AAAA records. Explicit MX hosts without usable addresses and temporary DNS failures never trigger this fallback ([RFC 5321 §5.1](https://www.rfc-editor.org/rfc/rfc5321.html#section-5.1)).

An MX target must name the host that owns the address record directly ([RFC 2181 §10.3](https://www.rfc-editor.org/rfc/rfc2181.html#section-10.3)). The resolver skips addresses reported under another name.

A single `MX 0 .` explicitly declines mail. Validation returns `null_mx` without trying A, AAAA or SMTP. Publishing other MX records alongside it violates [RFC 7505 §3](https://www.rfc-editor.org/rfc/rfc7505.html#section-3). The package rejects that mixed configuration as `no_mail`.

## Optional SMTP check

All three SMTP flags default to `false`. Set them in `config/email-validator.php` or the constructor configuration. Only literal booleans enable these checks. Request parameters have no effect on the configuration.

```php
return [
    'check_dns' => true,
    'check_smtp' => true,
    'check_smtp_recipient' => true,
    'check_smtp_catch_all' => false,
    'catch_all_cache_ttl' => 3600,
    'smtp_tls_mode' => 'required',
    'smtp_ehlo_domain' => 'mail.example.org',
    'smtp_timeout_ms' => 3000,
];
```

Replace `mail.example.org` with your own fully qualified client hostname. Choose an integer timeout from 100 to 10000 milliseconds.

- With `check_dns` or `check_smtp` disabled, no SMTP connections are made.
- With `check_smtp` enabled and `check_smtp_recipient` disabled, the client checks only the greeting and EHLO reply. The server sees the client IP and EHLO name. No mailbox is transmitted.
- With SMTP and recipient checks enabled, the recipient check uses the same connection. A failed SMTP handshake, timeout, policy refusal, unavailable public route or TLS failure yields `unknown`. The registration rule still passes if all prior checks passed.

The client uses the [resolved addresses](#mail-routing) directly, skips private and special-use addresses and attempts up to three distinct public IPs on TCP port 25. Connection attempts share one time budget. System DNS queries have separate timeouts.

### TLS policy for the recipient check

`smtp_tls_mode` affects only an explicitly enabled recipient check. It cannot enable DNS, SMTP or the recipient check by itself.

- `required` is the default. A server without STARTTLS yields `unknown` and never receives the address. Registration can continue if the other checks passed.
- `opportunistic` allows the original address to be transmitted in plaintext only when the server does not advertise STARTTLS. Set `'smtp_tls_mode' => 'opportunistic'` in the application configuration to opt in. Any other value keeps the default policy.

Both modes require a successful TLS handshake whenever STARTTLS is advertised. The client uses OpenSSL with TLS 1.2 or newer, verifies the certificate against the selected mail exchanger and repeats EHLO after TLS. A refused upgrade or a certificate error yields `unknown` without a plaintext retry.

In opportunistic mode the absence of STARTTLS cannot be authenticated. A network intermediary could hide the offer or observe the submitted address and alter an unencrypted reply. Keep `required` if confidentiality or reply integrity matters. See [RFC 8461, section 1](https://www.rfc-editor.org/rfc/rfc8461.html#section-1).

### Recipient status

```php
use P5ych0\EmailValidator\EmailValidator;

$input = $request->validate(['email' => ['required', 'string']]);
$result = app(EmailValidator::class)->check($input['email']);

if ($result->isValid()) {
    $canonical = $result->canonical();
    $recipientStatus = $result->recipientStatus();
    // Continue registration, including when the recipient status is unknown.
}
```

`recipientStatus()` is separate from the overall validation result.

- `accepted` means the server accepted the recipient or offered to forward mail. The address passes. A catch-all or delayed validation can still hide a nonexistent mailbox.
- `rejected` requires a permanent 5xx response with enhanced status `5.1.1` to the recipient command. The result has `reason() === 'recipient_rejected'`, `isValid() === false` and no canonical value.
- `unknown` covers ambiguous responses, including a bare `550`, `550 5.7.1`, temporary errors and failures before the recipient could be checked. `isValid()` returns `true`, `isRetryable()` returns `false`, `reason()` returns `null` and `canonical()` remains available. The Laravel `safe_email` rule passes.
- `null` means the check was disabled or skipped. Syntax, spoof, TLD, disposable and DNS checks retain their own failure reasons and can block registration before SMTP starts.

For a non-ASCII local part the server must advertise SMTPUTF8 in the active session. After STARTTLS only the new EHLO response counts. If SMTPUTF8 is absent, the result is `unknown` and the address stays local.

The recipient verdict always refers to the original submitted address. For `Jane.Doe+promo@googlemail.com` the recipient keeps the dots, case, tag and original domain. Only the comparison key becomes `janedoe@gmail.com`. Internationalized domains use their ASCII IDNA representation for transport.

The client uses an empty return path and sends the original recipient at most once. A separate control recipient requires explicit catch-all configuration. The client quits without sending message data. A refusal at the sender step cannot reject the recipient. No credentials or message body are sent. Verify ownership by email before granting privileges. Apply rate limits to registration requests and avoid exposing detailed SMTP responses publicly.

### Catch-all status

Catch-all detection is disabled by default and **never changes the validation result**. It is a domain-level observation. A mail server may accept any recipient, defer checks or change its policy later.

To enable it, set `'check_smtp_catch_all' => true` alongside the DNS, SMTP and recipient settings above. There is no catch-all rule parameter or per-call check. The selected checks must include recipient validation. A skipped, rejected or inconclusive original recipient never triggers a control recipient.

After the original address is accepted, the client may issue one additional `RCPT TO` with a random local part on the submitted domain. It uses the same SMTP connection, TLS policy and remaining time budget. There is no `DATA` command.

```php
$status = $result->catchAllStatus();
// In a FormRequest using HasEmailValues
$status = $request->emailResult('email')?->catchAllStatus();
```

- `suspected` means the server also accepted the random recipient.
- `not_detected` means the server explicitly rejected the random mailbox with an enhanced `5.1.1` status.
- `unknown` means the check was inconclusive, for example after a timeout or an ambiguous response.
- `null` means the check was disabled or skipped.

Only `suspected` and `not_detected` are cached. Laravel uses its default cache store. Standalone callers can inject a PSR-16 store with `new EmailValidator($config, cache: $cache)`. Cache keys are hashes of the package namespace and the lowercase original ASCII domain. The default `catch_all_cache_ttl` is 3600 seconds, capped at 86400. Set it to 0 to disable caching. Even on a cache hit, the submitted recipient gets its own check. Cache failures and control replies cannot reject the registration or change `recipientStatus()`.

## Local overrides

```php
return [
    'check_tld' => true,
    'check_spoof' => true,
    'check_disposable' => true,
    'check_dns' => true,
    'check_smtp' => false,
    'check_smtp_recipient' => false,
    'check_smtp_catch_all' => false,
    'protected_domains' => ['company.org'],
    'blocked_domains' => ['temporary.example.org'],
    'allowed_domains' => ['support.temporary.example.org'],
];
```

Local allow and block entries apply to subdomains. The most specific local entry wins and an allow entry wins a tie. These lists only affect disposable-domain filtering. For private TLDs you can disable `check_tld`. To keep all checks offline, disable `check_dns`.

## Data updates and tests

[arubacao/tld-checker](https://packagist.org/packages/arubacao/tld-checker) supplies TLD data. [elliotjreed/disposable-emails-filter](https://packagist.org/packages/elliotjreed/disposable-emails-filter) supplies disposable domains. The package also includes `tempmail.com` and its subdomains, which are missing from version 7.0.75 of the list. [Local overrides](#local-overrides) take priority. Both lists are local. Update them through Composer in the application, review the lockfile and restart long-running workers after deployment.

```bash
composer update arubacao/tld-checker elliotjreed/disposable-emails-filter
```

Run the package tests from this directory. Tests use injected DNS responses and local socket pairs without contacting external mail servers. Enable `pdo_sqlite` to include the in-memory Eloquent round trip.

```bash
composer install
composer validate --strict
composer test
```

Compatibility note for PHP 8.6.1 with Illuminate 12.78.0. The package tests pass with two deprecation notices from Illuminate Container and Support (`spl_object_hash()` and `mb_split()`). The Laravel 13 test run is clean.

## References

- [STARTTLS](https://www.rfc-editor.org/rfc/rfc3207.html), [SMTPUTF8](https://www.rfc-editor.org/rfc/rfc6531.html) and [enhanced mailbox status codes](https://www.rfc-editor.org/rfc/rfc3463.html#section-3.2)
- [Gmail dots](https://support.google.com/mail/answer/7436150), [Googlemail](https://support.google.com/mail/answer/10313) and [plus tags](https://support.google.com/a/users/answer/9282734)
- [Proton usernames](https://proton.me/support/change-username) and [Proton aliases](https://proton.me/support/addresses-and-aliases)
- [Outlook.com tags](https://support.microsoft.com/en-us/outlook/send-email-from-a-different-address-in-outlook-com), [Microsoft personal email domains](https://support.microsoft.com/en-us/outlook/settings-for-imap4-access-to-microsoft-personal-email-accounts) and [Exchange Online configuration](https://learn.microsoft.com/en-us/exchange/recipients-in-exchange-online/plus-addressing-in-exchange-online)
- [Yahoo disposable addresses](https://help.yahoo.com/kb/SLN28815.html) and [Yahoo domains](https://help.yahoo.com/kb/account/identify-domain-extension-yahoo-mail-sln36743.html)
- [Apple address eligibility](https://support.apple.com/en-us/118230) and [observed iCloud tag behavior](https://apple.gadgethacks.com/how-to/create-unlimited-icloud-email-address-variations-take-total-control-over-your-icloud-mail-inbox-0385502/)
- [Fastmail tags](https://www.fastmail.com/help/articles/360060591053/) and [Fastmail domains](https://www.fastmail.com/help/articles/6239365719055/)
- [Mailbox extensions](https://kb.mailbox.org/en/private/e-mail/mail-extensions/), [HEY labels](https://help.hey.com/article/884-labels), [Runbox tags](https://help.runbox.com/subaddressing-plus-addressing/) and [observed case handling, Table 6.2](https://digital.ub.uni-paderborn.de/hs/download/pdf/6935745#page=42)
- [IANA TLDs](https://data.iana.org/TLD/tlds-alpha-by-domain.txt), [SMTP](https://www.rfc-editor.org/rfc/rfc5321.html), [Null MX](https://www.rfc-editor.org/rfc/rfc7505.html) and [MD5 considerations](https://www.rfc-editor.org/rfc/rfc6151.html)

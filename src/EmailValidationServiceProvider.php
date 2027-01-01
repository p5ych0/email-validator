<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Validator;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use Psr\SimpleCache\CacheInterface;
use Throwable;
use WeakMap;

final class EmailValidationServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/../config/email-validator.php';
    private const string LANG = __DIR__ . '/../lang';
    private const string MESSAGE = 'email-validator::validation.safe_email';

    public function register(): void
    {
        // Resolve a published 0.2.2 setting before Laravel supplies the new default.
        $config = $this->app->make('config');
        if ($config->has('email-validator.lowercase_ascii_local_part') && !$config->has('email-validator.local_part_case')) {
            $config->set('email-validator.local_part_case', LocalPartCase::fromConfig($config->get('email-validator'))->value);
        }
        $this->mergeConfigFrom(self::CONFIG, 'email-validator');
        $this->app->instance(ValidatedEmails::class, new ValidatedEmails());

        $this->app->singleton(EmailValidator::class, static function ($app) {
            $config = $app['config']->get('email-validator', []);
            $smtpEnabled = ($config['check_dns'] ?? true) === true && ($config['check_smtp'] ?? false) === true;
            $cache = null;
            if ($smtpEnabled && ($config['check_smtp_recipient'] ?? false) === true
                && ($config['check_smtp_catch_all'] ?? false) === true && ($config['catch_all_cache_ttl'] ?? 3600) > 0) {
                try {
                    $cache = $app->make('cache.store');
                } catch (Throwable) {
                    // A missing or unavailable cache must not prevent validation.
                }
            }

            return new EmailValidator(
                $config,
                $app->make(MailDomainChecker::class),
                $smtpEnabled ? $app->make(SmtpProbe::class) : null,
                $cache instanceof CacheInterface ? $cache : null,
            );
        });
    }

    public function boot(Factory $factory): void
    {
        $this->loadTranslationsFrom(self::LANG, 'email-validator');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                self::CONFIG => $this->app->configPath('email-validator.php'),
            ], 'email-validator-config');
            $this->publishes([
                self::LANG => $this->app->langPath('vendor/email-validator'),
            ], 'email-validator-translations');
        }

        // Refresh only our own fallback on repeated validation, without retaining validators in long-lived workers.
        $defaults = new WeakMap();
        $factory->extend('safe_email', function (
            $attribute,
            #[\SensitiveParameter] $value,
            array $parameters,
            #[\SensitiveParameter] Validator $validator,
        ) use ($defaults): bool {
            $result = $this->app->make(ValidatedEmails::class)->validate(
                $validator,
                $attribute,
                $value,
                $parameters,
                $this->app->make(EmailValidator::class),
                $this->app['config']->get('email-validator.return_type', 'string'),
            );

            if ($result->isValid()) {
                return true;
            }

            $current = $validator->fallbackMessages['safe_email'] ?? null;
            if ($current === null || $current === ($defaults[$validator] ?? null)) {
                $translator = $validator->getTranslator();
                $message = $translator->get(self::MESSAGE);
                $defaults[$validator] = $message === self::MESSAGE
                    ? $translator->get(self::MESSAGE, [], 'en')
                    : $message;
                $validator->fallbackMessages['safe_email'] = $defaults[$validator];
            }

            // A false return would make Laravel add the failure again without the reason.
            $validator->addFailure($attribute, 'SafeEmail', [...$parameters, 'reason' => $result->reason()]);

            return true;
        });

        $factory->replacer('safe_email', static function (
            #[\SensitiveParameter] string $message,
            $attribute,
            $rule,
            array $parameters,
            #[\SensitiveParameter] Validator $validator,
        ): string {
            return str_replace(':reason', $parameters['reason'] ?? ':reason', $message);
        });
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Validator;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use WeakMap;

final class EmailValidationServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/../config/email-validator.php';
    private const string LANG = __DIR__ . '/../lang';
    private const string MESSAGE = 'email-validator::validation.safe_email';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'email-validator');

        $this->app->singleton(EmailValidator::class, static function ($app) {
            $config = $app['config']->get('email-validator', []);
            $smtpEnabled = ($config['check_dns'] ?? true) === true && ($config['check_smtp'] ?? false) === true;

            return new EmailValidator(
                $config,
                $app->make(MailDomainChecker::class),
                $smtpEnabled ? $app->make(SmtpProbe::class) : null,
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
            $value,
            array $parameters,
            Validator $validator,
        ) use ($defaults): bool {
            $valid = is_string($value) && $this->app->make(EmailValidator::class)->isValid(
                $value,
                $parameters === [] ? null : $parameters,
            );

            if ($valid) {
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

            return false;
        });
    }
}

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\ServiceProvider;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Smtp\SmtpProbe;

final class EmailValidationServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/../config/email-validator.php';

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
        if ($this->app->runningInConsole()) {
            $this->publishes([
                self::CONFIG => $this->app->configPath('email-validator.php'),
            ], 'email-validator-config');
        }

        $factory->extend('safe_email', function ($attribute, $value, array $parameters): bool {
            return is_string($value) && $this->app->make(EmailValidator::class)->isValid(
                $value,
                $parameters === [] ? null : $parameters,
            );
        }, 'Укажіть коректну адресу електронної пошти для поля :attribute.');
    }
}

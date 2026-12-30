<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidationServiceProvider;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Facades\Validator;
use PHPUnit\Framework\TestCase;

final class LaravelTest extends TestCase
{
    /** @return array{Container, Factory} */
    private function bootProvider(array $config = []): array
    {
        $app = new class extends Container {
            public function runningInConsole(): bool
            {
                return true;
            }

            public function configPath(string $file): string
            {
                return '/app/config/' . $file;
            }
        };
        $app->instance('config', new Repository(['email-validator' => $config]));
        $app->instance(MailDomainChecker::class, new MailDomainChecker(static function ($name, $type) {
            return $type === DNS_MX ? [] : [['ip' => '192.0.2.5']];
        }));
        $factory = new Factory(new Translator(new ArrayLoader(), 'en'), $app);
        $provider = new EmailValidationServiceProvider($app);
        $provider->register();
        $provider->boot($factory);

        return [$app, $factory];
    }

    public function testValidationMessageIsEnglishAndCanBeOverridden(): void
    {
        [, $factory] = $this->bootProvider();
        $data = ['contact' => 'wrong'];
        $rules = ['contact' => 'required|safe_email:syntax'];
        $invalid = $factory->make($data, $rules, [], ['contact' => 'billing email']);
        self::assertSame('The billing email field must be a valid email address.', $invalid->errors()->first('contact'));

        $custom = $factory->make($data, $rules, ['contact.safe_email' => 'Please check your email address.']);
        self::assertSame('Please check your email address.', $custom->errors()->first('contact'));
    }

    public function testLaravelConfigurationExtendsCanonicalizationByExactDomain(): void
    {
        [$app] = $this->bootProvider([
            'domain_rules' => [
                'example.org' => ['lowercase', 'strip_plus'],
                'mail.example.net' => ['ignore_dots', 'ignore_dashes', 'ignore_underscores'],
            ],
        ]);
        $validator = $app->make(EmailValidator::class);
        $result = $validator->check('Jane.Doe+news@EXAMPLE.ORG', checks: ['syntax']);
        self::assertSame('jane.doe@example.org', $result->canonical());
        self::assertSame('JaneDoe+news@mail.example.net', $validator->canonicalize('J.a-ne_Doe+news@mail.example.net'));
        self::assertSame('Jane.Doe+news@sub.example.org', $validator->canonicalize('Jane.Doe+news@sub.example.org'));
        self::assertSame('janedoe@gmail.com', $validator->canonicalize('Jane.Doe+news@googlemail.com'));
        self::assertSame('janedoe@proton.me', $validator->canonicalize('Jane-Doe+news@proton.me'));
    }

    public function testServiceRegistrationAndPublishedConfiguration(): void
    {
        [$app] = $this->bootProvider();
        self::assertTrue($app['config']->get('email-validator.check_dns'));
        self::assertSame('hex', $app['config']->get('email-validator.fingerprint_format'));
        self::assertSame(32, $app['config']->get('email-validator.fingerprint_length'));
        self::assertSame($app->make(EmailValidator::class), $app->make(EmailValidator::class));
        $published = EmailValidationServiceProvider::pathsToPublish(
            EmailValidationServiceProvider::class,
            'email-validator-config'
        );
        self::assertCount(1, $published);
        self::assertFileExists(array_keys($published)[0]);
        self::assertSame('/app/config/email-validator.php', array_values($published)[0]);
        $config = require array_keys($published)[0];
        self::assertSame([], $config['domain_rules']);
        self::assertSame($config, $app['config']->get('email-validator'));
    }

    public function testLaravelRuleAndFacade(): void
    {
        [$app, $factory] = $this->bootProvider(['blocked_domains' => ['blocked.org']]);
        $rules = ['email' => ['required', 'safe_email']];
        self::assertTrue($factory->make(['email' => 'Jane.Doe+news@gmail.com'], $rules)->passes());
        $independentFields = $factory->make([
            'contact' => 'user@blocked.org',
            'registration' => 'user@blocked.org',
            'default' => 'user@blocked.org',
        ], [
            'contact' => ['required', 'safe_email:syntax'],
            'registration' => 'required|safe_email:tld,spoof,disposable',
            'default' => ['required', 'safe_email'],
        ]);
        self::assertSame(['registration', 'default'], $independentFields->errors()->keys());
        foreach (['wrong', null, [], ['a@example.org'], 42, 'me@blocked.org', 'x@mailinator.com'] as $bad) {
            self::assertTrue($factory->make(['email' => $bad], $rules)->fails());
        }

        $previous = Validator::getFacadeApplication();
        try {
            Validator::setFacadeApplication($app);
            self::assertSame('janedoe@gmail.com', Validator::canonicalize('J.A.N.E.D.O.E@googlemail.com'));
            self::assertSame('c262e6a69656c785042642a12b70b77d', Validator::fingerprint(
                'janedoe@gmail.com',
                '0123456789abcdef0123456789abcdef',
            ));
            self::assertFalse(Validator::isValid('x@blocked.org'));
            self::assertTrue(Validator::isValid('x@blocked.org', checks: ['TLD', 'spoof']));
            self::assertFalse(Validator::check('x@blocked.org', ['disposable'])->isValid());
        } finally {
            Validator::clearResolvedInstance(EmailValidator::class);
            Validator::setFacadeApplication($previous);
        }
    }
}

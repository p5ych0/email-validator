<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\ValidatedInput;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Email;
use P5ych0\EmailValidator\EmailValidationServiceProvider;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Facades\Validator;
use P5ych0\EmailValidator\HasEmailValues;
use P5ych0\EmailValidator\Smtp\SmtpProbe;
use P5ych0\EmailValidator\ValidationResult;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ReflectionClass;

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

            public function langPath(string $file): string
            {
                return '/app/lang/' . $file;
            }
        };
        $app->instance('config', new Repository(['email-validator' => $config]));
        $app->instance(MailDomainChecker::class, new MailDomainChecker(static function ($name, $type) {
            return $type === DNS_MX ? [] : [['ip' => '192.0.2.5']];
        }));
        $translator = new Translator(new FileLoader(new Filesystem(), []), 'en');
        $translator->setFallback('en');
        $app->instance('translator', $translator);
        $factory = new Factory($translator, $app);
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
        self::assertSame('invalid_address', $invalid->failed()['contact']['SafeEmail']['reason']);

        $custom = $factory->make($data, $rules, ['contact.safe_email' => 'Please check your email address.']);
        self::assertSame('Please check your email address.', $custom->errors()->first('contact'));
    }

    public function testFailedRuleKeepsPerFieldReasonsAndSupportsExplicitReasonMessages(): void
    {
        [$app, $factory] = $this->bootProvider(['blocked_domains' => ['blocked.org']]);
        $app['translator']->setLocale('uk');
        $validator = $factory->make([
            'contacts' => [
                ['email' => 'me@blocked.org'],
                ['email' => 'invalid'],
                ['email' => 'me@example.org'],
                ['email' => null],
                ['email' => ['invalid']],
            ],
        ], [
            'contacts.*.email' => 'nullable|safe_email:object,tld,disposable',
        ], [
            'contacts.*.email.safe_email' => ':reason',
        ]);

        self::assertTrue($validator->fails());
        self::assertSame([
            'contacts.0.email' => ['disposable'],
            'contacts.1.email' => ['invalid_address'],
            'contacts.4.email' => ['invalid_address'],
        ], $validator->errors()->toArray());
        self::assertSame(
            ['object', 'tld', 'disposable', 'reason' => ValidationResult::DISPOSABLE],
            $validator->failed()['contacts.0.email']['SafeEmail'],
        );

        $validator->setData(['contacts' => [['email' => null], ['email' => 'ok@example.org']]]);
        self::assertTrue($validator->passes());
        self::assertSame([], $validator->failed());
    }

    public function testFailuresRespectBailStopOnFirstFailureAndMessageOverrides(): void
    {
        [, $factory] = $this->bootProvider();
        $validator = $factory->make([
            'primary' => 'bad', 'backup' => 'bad',
        ], [
            'primary' => 'bail|safe_email:syntax|min:10', 'backup' => 'safe_email',
        ], [
            'primary.safe_email' => 'Rejected :attribute (:reason).',
        ])->stopOnFirstFailure();

        self::assertTrue($validator->fails());
        self::assertSame(['primary' => ['Rejected primary (invalid_address).']], $validator->errors()->toArray());
        self::assertSame(['primary' => ['SafeEmail' => ['syntax', 'reason' => 'invalid_address']]], $validator->failed());
    }

    public function testFormRetainsRejectedResultsWithoutProjectingValuesOrRepeatingDns(): void
    {
        [$app, $factory] = $this->bootProvider();
        $queries = 0;
        $app->instance(MailDomainChecker::class, new MailDomainChecker(static function () use (&$queries) {
            ++$queries;

            return false;
        }));
        $form = $this->form($app, $factory, [
            'email' => 'ok@example.org', 'contacts' => [['email' => 'dns@example.org']],
            'backup' => 'bad', 'invalid' => 42,
        ], [
            'email' => 'safe_email:object,syntax', 'contacts.*.email' => 'safe_email:object,dns',
            'backup' => 'safe_email', 'invalid' => 'safe_email:object',
        ]);

        try {
            $form->validateResolved();
            self::fail('Expected safe_email failures.');
        } catch (ValidationException $e) {
            self::assertSame('dns_temporary', $e->validator->failed()['contacts.0.email']['SafeEmail']['reason']);
        }
        $result = $form->emailResult('contacts.0.email');
        self::assertSame(ValidationResult::DNS_TEMPORARY, $result->reason());
        self::assertTrue($result->isRetryable());
        self::assertNull($result->email());
        self::assertSame(ValidationResult::INVALID_ADDRESS, $form->emailResult('backup')->reason());
        self::assertSame(ValidationResult::INVALID_ADDRESS, $form->emailResult('invalid')->reason());
        self::assertSame(42, $form->invalid);
        self::assertSame('ok@example.org', $form->email);
        self::assertNull($form->emailResult('email'));
        self::assertSame(1, $queries);
    }

    public function testLaterPassingRuleCannotHideAnEarlierFailureAndRevalidationClearsIt(): void
    {
        [$app, $factory] = $this->bootProvider(['blocked_domains' => ['blocked.org']]);
        $form = $this->form($app, $factory, ['email' => 'a@blocked.org'], [
            'email' => 'safe_email:disposable|safe_email:syntax',
        ]);
        try {
            $form->validateResolved();
            self::fail('Expected the disposable check to reject the address.');
        } catch (ValidationException $e) {
            self::assertSame('disposable', $e->validator->failed()['email']['SafeEmail']['reason']);
            self::assertSame('disposable', $form->emailResult('email')?->reason());
            $e->validator->setData(['email' => 'ok@example.org']);
        }

        $form->validateResolved();
        self::assertTrue($form->emailResult('email')->isValid());
        self::assertSame('ok@example.org', $form->validated('email'));
    }

    public function testRuleUsesTheLocaleAtValidationTimeAndRespectsTheFallback(): void
    {
        [$app, $factory] = $this->bootProvider();
        $validator = $factory->make(
            ['contact' => 'wrong'],
            ['contact' => 'safe_email:syntax'],
            [],
            ['contact' => 'email'],
        );

        $app['translator']->setLocale('uk');
        self::assertTrue($validator->fails());
        self::assertSame('Укажіть коректну адресу електронної пошти в полі «email».', $validator->errors()->first('contact'));
        $app['translator']->setLocale('en');
        self::assertTrue($validator->fails());
        self::assertSame('The email field must be a valid email address.', $validator->errors()->first('contact'));

        $app['translator']->setLocale('fr');
        $app['translator']->setFallback('uk');
        self::assertTrue($validator->fails());
        self::assertSame('Укажіть коректну адресу електронної пошти в полі «email».', $validator->errors()->first('contact'));
        $app['translator']->setFallback('de');
        self::assertTrue($validator->fails());
        self::assertSame('The email field must be a valid email address.', $validator->errors()->first('contact'));
    }

    public function testApplicationTranslationsAndFieldOverridesHavePriority(): void
    {
        [$app, $factory] = $this->bootProvider();
        $translator = $app['translator'];
        $translator->setLocale('fr');
        $translator->addLines(['validation.safe_email' => 'Check :attribute.'], 'fr', 'email-validator');
        $data = ['email' => 'test@mailinator.com'];
        $rules = ['email' => 'safe_email:disposable'];
        self::assertSame('Check email.', $factory->make($data, $rules)->errors()->first('email'));

        $translator->addLines(['validation.safe_email' => 'Application message.'], 'fr');
        self::assertSame('Application message.', $factory->make($data, $rules)->errors()->first('email'));
        $custom = $factory->make($data, $rules, ['email.safe_email' => 'Field message.']);
        self::assertSame('Field message.', $custom->errors()->first('email'));
    }

    public function testExplicitValidatorFallbackSurvivesLocaleChanges(): void
    {
        [$app, $factory] = $this->bootProvider();
        $validator = $factory->make(['email' => 'bad'], ['email' => 'safe_email:syntax']);
        $validator->setFallbackMessages(['safe_email' => 'Please check :attribute.']);
        self::assertSame('Please check email.', $validator->errors()->first('email'));

        $app['translator']->setLocale('uk');
        self::assertTrue($validator->fails());
        self::assertSame('Please check email.', $validator->errors()->first('email'));
    }

    public function testPublishedTranslationsCoverEveryFailureReason(): void
    {
        [$app] = $this->bootProvider();
        $published = EmailValidationServiceProvider::pathsToPublish(
            EmailValidationServiceProvider::class,
            'email-validator-translations',
        );
        self::assertSame(['/app/lang/vendor/email-validator'], array_values($published));
        $reasons = (new ReflectionClass(ValidationResult::class))->getConstants();
        foreach (['en', 'uk'] as $locale) {
            $lines = require array_key_first($published) . "/$locale/validation.php";
            self::assertStringContainsString(':attribute', $lines['safe_email']);
            self::assertEqualsCanonicalizing(array_values($reasons), array_keys($lines['reasons']));
            foreach ($reasons as $reason) {
                $key = 'email-validator::validation.reasons.' . $reason;
                self::assertNotEmpty($lines['reasons'][$reason]);
                self::assertSame($lines['reasons'][$reason], $app['translator']->get($key, [], $locale, false));
            }
        }
    }

    public function testLaravelConfigurationExtendsCanonicalizationByExactDomain(): void
    {
        [$app] = $this->bootProvider([
            'local_part_case' => 'provider',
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

    public function testFormRequestKeepsProviderKeysSeparateFromSubmittedValues(): void
    {
        [$app, $factory] = $this->bootProvider();
        $data = ['email' => 'Jane.Doe+shop@OUTLOOK.com', 'backup' => 'Jane-Shop@yahoo.com'];
        $form = $this->form($app, $factory, $data, [
            'email' => 'safe_email:object,syntax',
            'backup' => 'safe_email:string,syntax',
        ]);
        $form->validateResolved();

        self::assertSame($data, $form->all());
        self::assertSame($data['email'], $form->validated('email')->original());
        self::assertSame('jane.doe@outlook.com', $form->validated('email')->canonical());
        self::assertSame($data['backup'], $form->validated('backup'));
        self::assertSame('jane-shop@yahoo.com', $form->emailResult('backup')->canonical());
    }

    public function testLegacyConfigSurvivesLaravelDefaultMerging(): void
    {
        foreach ([['provider', false, 'MÜLLER'], ['ascii', true, 'mÜller']] as [$mode, $legacy, $expected]) {
            [$app] = $this->bootProvider(['lowercase_ascii_local_part' => $legacy]);
            self::assertSame($mode, $app['config']->get('email-validator.local_part_case'));
            $validator = $app->make(EmailValidator::class);
            self::assertSame($expected . '@example.org', $validator->canonicalize('MÜLLER@example.org'));
        }
    }

    public function testUnicodeKeepsFormInputAndUsesTheConfiguredKey(): void
    {
        [$app, $factory] = $this->bootProvider([
            'lowercase_ascii_local_part' => false,
            'local_part_case' => 'unicode',
            'fingerprint_key' => str_repeat('k', 32),
        ]);
        $form = $this->form($app, $factory, ['email' => 'Іван@example.org'], ['email' => 'safe_email:object,syntax']);
        $form->validateResolved();
        $email = $form->validated('email');
        self::assertSame('Іван@example.org', $email->original());
        self::assertSame('іван@example.org', $email->canonical());
        self::assertSame($app->make(EmailValidator::class)->fingerprint('іван@example.org'), $email->fingerprint());
    }

    public function testServiceRegistrationAndPublishedConfiguration(): void
    {
        [$app] = $this->bootProvider();
        self::assertSame('string', $app['config']->get('email-validator.return_type'));
        self::assertSame('unicode', $app['config']->get('email-validator.local_part_case'));
        self::assertFalse($app['config']->has('email-validator.lowercase_ascii_local_part'));
        self::assertNull($app['config']->get('email-validator.fingerprint_key'));
        self::assertFalse($app['config']->get('email-validator.check_smtp_catch_all'));
        self::assertSame(3600, $app['config']->get('email-validator.catch_all_cache_ttl'));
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

    private function form(Container $app, Factory $factory, array $data, array $rules): FormRequest
    {
        $request = new class extends FormRequest {
            use HasEmailValues;

            public ?Email $atValidation = null;

            protected function passedValidation(): void
            {
                $email = $this->validated('email');
                if ($email instanceof Email && $email === $this->emailResult('email')?->email()) {
                    $this->atValidation = $email;
                }
            }

            protected function getRedirectUrl(): string
            {
                return '/';
            }
        };
        $request->initialize([], $data, [], [], [], ['REQUEST_METHOD' => 'POST']);
        $request->setContainer($app)->setValidator($factory->make($data, $rules));

        return $request;
    }

    public function testOptInFormRequestProjectsOnlySuccessfulValidatedFields(): void
    {
        [$app, $factory] = $this->bootProvider();
        $original = 'Jane.Doe+news@GoogleMail.com';
        $data = [
            'email' => $original, 'contact' => $original, 'optional' => null, 'secret' => $original,
            'skip' => $original, 'users' => [['mail' => $original], ['mail' => 'two@example.org']],
        ];
        $rules = [
            'email' => 'required|string|safe_email:object|ends_with:GoogleMail.com',
            'contact' => 'safe_email',
            'optional' => 'nullable|safe_email:object',
            'skip' => 'safe_email:object,syntax|exclude',
            'users.*.mail' => 'safe_email:tld,spoof,object',
        ];
        $form = $this->form($app, $factory, $data, $rules);
        self::assertSame($original, $form->email);
        $form->validateResolved();
        $email = $form->email;
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($email, $form->atValidation);
        self::assertSame('janedoe@gmail.com', $email->canonical());
        self::assertSame($email, $form->validated('email'));
        self::assertSame($email, $form->emailResult('email')->email());
        self::assertInstanceOf(ValidatedInput::class, $form->safe());
        self::assertSame($email, $form->safe()['email']);
        self::assertSame(['email' => $email], $form->safe(['email']));
        self::assertSame($original, $form->contact);
        self::assertSame($original, $form->validated('contact'));
        self::assertSame($original, $form->emailResult('contact')->email()->original());
        self::assertNull($form->validated('optional'));
        self::assertSame('fallback', $form->validated('secret', 'fallback'));
        self::assertArrayNotHasKey('skip', $form->validated());
        foreach (['secret', 'skip', 'optional'] as $skipped) {
            self::assertNull($form->emailResult($skipped));
        }
        self::assertSame($original, $form->validated('users.0.mail')->original());
        self::assertSame('two@example.org', $form->safe()['users'][1]['mail']->original());
        self::assertSame($form->emailResult('users.1.mail')->email(), $form->validated('users.1.mail'));
        self::assertSame($data, $form->all());
        self::assertSame($original, $form->input('email'));
        self::assertSame($original, $factory->make($data, $rules)->validated()['email']);
    }

    public function testExplicitStringOverridesObjectDefaultAndRequestsStayIsolated(): void
    {
        [$app, $factory] = $this->bootProvider(['return_type' => 'object', 'check_dns' => false]);
        $data = ['email' => 'hello@example.org'];
        $first = $this->form($app, $factory, $data, ['email' => 'safe_email']);
        $second = $this->form($app, $factory, $data, ['email' => 'safe_email:string']);
        $first->validateResolved();
        $second->validateResolved();
        self::assertInstanceOf(Email::class, $first->email);
        self::assertSame($data, $second->validated());
        self::assertSame($data['email'], $second->email);
        self::assertNotSame($first->emailResult('email'), $second->emailResult('email'));
    }

    public function testNumericKeysAndEscapedDotsWorkAcrossContainerClones(): void
    {
        [$app, $factory] = $this->bootProvider();
        $data = ['one@example.org', 'two@example.org'];
        $rules = ['*' => 'safe_email:syntax,object'];
        self::assertSame($data, $factory->make($data, $rules)->validated());
        $list = $this->form(clone $app, $factory, $data, $rules);
        $list->validateResolved();
        self::assertSame($data[0], $list->emailResult(0)->email()->original());
        self::assertSame($data[1], $list->validated(1)->original());

        $form = $this->form($app, $factory, [
            'user.email' => $data[0],
            'user' => ['email' => $data[1]],
        ], [
            'user\.email' => 'safe_email:object,syntax',
            'user.email' => 'safe_email:string,syntax',
        ]);
        $form->validateResolved();
        self::assertSame($data[0], $form->validated()['user.email']->original());
        self::assertSame($data[0], $form->{'user.email'}->original());
        self::assertSame($data[1], $form->validated('user.email'));
    }

    public function testRevalidationReplacesPreviouslyAcceptedValues(): void
    {
        [$app, $factory] = $this->bootProvider();
        $form = $this->form($app, $factory, ['email' => 'x@example.org'], ['email' => 'safe_email:object']);
        $form->validateResolved();
        self::assertInstanceOf(Email::class, $form->email);
        $form->setValidator($factory->make(['email' => null], ['email' => 'nullable|safe_email:object']));
        $form->validateResolved();
        self::assertNull($form->emailResult('email'));
        self::assertNull($form->validated('email'));
        self::assertSame('x@example.org', $form->email);
    }

    public function testAFormatAlonePreservesDefaultChecksAndFailureExposesNoObject(): void
    {
        [$app, $factory] = $this->bootProvider(['blocked_domains' => ['blocked.org']]);
        $data = ['email' => 'valid@example.org', 'other' => 'me@blocked.org'];
        $form = $this->form($app, $factory, $data, ['email' => 'safe_email:object', 'other' => 'safe_email:object']);
        try {
            $form->validateResolved();
            self::fail('The default disposable-domain check was skipped.');
        } catch (ValidationException $e) {
            self::assertSame(['other'], array_keys($e->errors()));
        }
        self::assertSame($data['email'], $form->email);
        self::assertNull($form->emailResult('email'));
    }

    public function testInvalidModifiersCannotChangeTheCheckSetOrEnableCatchAll(): void
    {
        [$app, $factory] = $this->bootProvider();
        foreach (['object,string', 'string,string', 'catch_all', 'object,smtp_catch_all'] as $parameters) {
            try {
                $factory->make(['email' => 'a@example.org'], ['email' => "safe_email:$parameters"])->passes();
                self::fail('Unexpected modifier accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testFormReturnsCachedCatchAllMetadataWithoutRepeatingNetworkChecks(): void
    {
        [$app, $factory] = $this->bootProvider([
            'check_smtp' => true, 'check_smtp_recipient' => true, 'check_smtp_catch_all' => true,
            'smtp_ehlo_domain' => 'sender.example.org',
        ]);
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('get')->willReturn('suspected');
        $app->instance('cache.store', $cache);
        $queries = 0;
        $app->instance(MailDomainChecker::class, new MailDomainChecker(static function ($name, $type) use (&$queries) {
            ++$queries;

            return $type === DNS_MX ? [] : [['ip' => '1.1.1.1']];
        }));
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($server, "220 ready\r\n250 STARTTLS\r\n220 go\r\n250 hello\r\n250 sender\r\n250 OK\r\n");
        stream_socket_shutdown($server, STREAM_SHUT_WR);
        $app->instance(SmtpProbe::class, new SmtpProbe(static fn () => $client, static fn () => true));
        $form = $this->form($app, $factory, ['email' => 'x@example.org'], ['email' => 'safe_email:object']);
        $form->validateResolved();
        self::assertSame('accepted', $form->emailResult('email')->recipientStatus());
        self::assertSame('suspected', $form->emailResult('email')->catchAllStatus());
        self::assertSame($form->email, $form->safe()['email']);
        self::assertSame($form->email, $form->validated('email'));
        self::assertSame(2, $queries);
        self::assertSame(1, substr_count(stream_get_contents($server), 'RCPT TO:'));
        fclose($server);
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

<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use P5ych0\EmailValidator\Casts\EmailCast;
use P5ych0\EmailValidator\Casts\EmailInboundCast;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\InvalidAddress;
use P5ych0\EmailValidator\Exception\SuspiciousAddress;
use P5ych0\EmailValidator\Facades\Validator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TracePrivacyTest extends TestCase
{
    private const string ADDRESS = 'TraceAlias..Tag@example.org';
    private const string KEY = 'TraceAlias-0123456789abcdef0123456789abcdef';

    public function testNestedCallsHideAddressesAndLocalParts(): void
    {
        $validator = new EmailValidator();
        self::assertPrivate(InvalidAddress::class, fn () => $validator->fingerprint(self::ADDRESS, self::KEY));
        self::assertPrivate(InvalidAddress::class, fn () => $validator->parse('TraceAlias_bad@gmail.com'));
        self::assertPrivate(SuspiciousAddress::class, fn () => $validator->parse("TraceAlias\u{0430}@example.org"));
    }

    public function testDependencyExceptionsDoNotExposeTheInput(): void
    {
        $validator = new EmailValidator([], new MailDomainChecker(static fn () => throw new RuntimeException('DNS')));
        self::assertPrivate(RuntimeException::class, fn () => $validator->check('TraceAlias@example.org', ['dns']));
        self::assertPrivate(RuntimeException::class, fn () => $validator->isValid('TraceAlias@example.org', ['dns']));
    }

    public function testFacadeDoesNotExposeTheForwardedArgumentArray(): void
    {
        $previous = Validator::getFacadeApplication();
        try {
            Validator::setFacadeApplication(new Container());
            Validator::swap(new EmailValidator());
            self::assertPrivate(InvalidAddress::class, fn () => Validator::fingerprint(self::ADDRESS, key: self::KEY));
        } finally {
            Validator::clearResolvedInstance(EmailValidator::class);
            Validator::setFacadeApplication($previous);
        }
    }

    public function testCastArgumentsIncludeTheValueAndThePreviousModelData(): void
    {
        $previous = Container::getInstance();
        try {
            Container::setInstance(new Container());
            Container::getInstance()->instance(EmailValidator::class, new EmailValidator());
            $model = new class extends Model {};
            $attributes = ['email' => 'TraceAlias@example.org'];
            $model->setRawAttributes($attributes);
            $args = [$model, 'email', self::ADDRESS, $attributes];
            self::assertPrivate(InvalidAddress::class, fn () => (new EmailCast())->get(...$args));
            self::assertPrivate(InvalidAddress::class, fn () => (new EmailInboundCast())->set(...$args));
        } finally {
            Container::setInstance($previous);
        }
    }

    private static function assertPrivate(string $expected, callable $operation): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $operation();
        } catch (Throwable $error) {
            self::assertInstanceOf($expected, $error);
            self::assertStringNotContainsStringIgnoringCase('TraceAlias', (string) $error);
            self::assertArrayHasKey('args', $error->getTrace()[0]);
            foreach ($error->getTrace() as $frame) {
                if (($frame['class'] ?? null) === self::class) {
                    break;
                }
                // Formatted traces omit array contents. Inspect the captured arguments too.
                self::assertStringNotContainsStringIgnoringCase('TraceAlias', print_r($frame['args'], true));
            }

            return;
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        self::fail('Expected ' . $expected);
    }
}

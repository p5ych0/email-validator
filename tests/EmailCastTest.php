<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator\Tests;

use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Stringable;
use InvalidArgumentException;
use LogicException;
use P5ych0\EmailValidator\Casts\EmailCast;
use P5ych0\EmailValidator\Casts\EmailInboundCast;
use P5ych0\EmailValidator\Dns\MailDomainChecker;
use P5ych0\EmailValidator\Email;
use P5ych0\EmailValidator\EmailValidator;
use P5ych0\EmailValidator\Exception\EmailValidationException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class EmailCastTest extends TestCase
{
    private const string ADDRESS = 'Jane.Doe+promo@googlemail.com';
    private const string KEY = '0123456789abcdef0123456789abcdef';
    private const array CASTS = [EmailCast::class, EmailInboundCast::class];

    private ContainerContract $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        Container::setInstance(new Container());
        $this->configure([]);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function testOriginalOnlyByDefaultWithScalarSerializationAndNoKey(): void
    {
        foreach (self::CASTS as $cast) {
            $model = $this->model($cast);
            $model->email = self::ADDRESS;

            if ($cast === EmailCast::class) {
                self::assertInstanceOf(Email::class, $model->email);
                self::assertSame('janedoe@gmail.com', $model->email->canonical());
            } else {
                self::assertSame(self::ADDRESS, $model->email);
            }

            self::assertSame(['email' => self::ADDRESS], $model->getAttributes());
            self::assertSame(['email' => self::ADDRESS], $model->toArray());
            self::assertJsonStringEqualsJsonString('{"email":"Jane.Doe+promo@googlemail.com"}', $model->toJson());

            $model->email = null;
            self::assertNull($model->email);
            self::assertSame(['email' => null], $model->toArray());
        }
    }

    public function testInternationalDomainStaysIntactInTheOriginalColumn(): void
    {
        $address = 'info@bücher.de';
        $canonical = 'info@xn--bcher-kva.de';
        $email = $this->validator()->parse($address);
        $this->configure(['fingerprint_key' => self::KEY]);
        foreach (self::CASTS as $cast) {
            $model = $this->model($cast);
            $model->email = $email;
            self::assertSame(['email' => $address], $model->getAttributes());

            $model = $this->model($cast . ':full');
            $model->email = $address;
            self::assertSame([
                'email' => $address,
                'email_canonical' => $canonical,
                'email_fingerprint' => substr(hash_hmac('sha256', $canonical, self::KEY), 0, 32),
            ], $model->getAttributes());
            self::assertSame($address, $model->toArray()['email']);
        }
    }

    public function testFullCastsPersistTheOriginalWithTheFoldedKeyAndItsFingerprint(): void
    {
        $this->configure(['fingerprint_key' => self::KEY]);
        $original = "И\u{0306}осип@example.org";
        $canonical = 'йосип@example.org';
        foreach (self::CASTS as $cast) {
            $model = $this->model($cast . ':full');
            $model->email = $original;
            self::assertSame([
                'email' => $original,
                'email_canonical' => $canonical,
                'email_fingerprint' => $this->validator()->fingerprint($canonical, self::KEY),
            ], $model->getAttributes());
            self::assertSame($original, (string) $model->email);
        }
    }

    public function testFullWritesAndClearsThreeColumnsForTheCastedAttribute(): void
    {
        $this->configure(['fingerprint_key' => self::KEY]);
        foreach (self::CASTS as $cast) {
            $model = $this->model($cast . ':full', 'contact');
            $model->contact = self::ADDRESS;
            self::assertSame([
                'contact' => self::ADDRESS,
                'contact_canonical' => 'janedoe@gmail.com',
                'contact_fingerprint' => 'c262e6a69656c785042642a12b70b77d',
            ], $model->getAttributes());
            $model->contact = null;
            self::assertSame([
                'contact' => null,
                'contact_canonical' => null,
                'contact_fingerprint' => null,
            ], $model->getAttributes());
        }
    }

    public function testEmailAssignmentUsesLocalRulesAndKeyEvenWhenTheObjectWasCreatedElsewhere(): void
    {
        $address = 'Jane+promo@example.org';
        $foreign = $this->validator(['fingerprint_key' => str_repeat('x', 32)])->parse($address);
        $this->configure([
            'domain_rules' => ['example.org' => ['lowercase', 'strip_plus']],
            'fingerprint_key' => self::KEY,
            'fingerprint_length' => 64,
        ]);
        $canonical = 'jane@example.org';
        $digest = hash_hmac('sha256', $canonical, self::KEY);

        foreach (self::CASTS as $cast) {
            $model = $this->model($cast . ':full,normalized,digest');
            $model->email = $foreign;
            self::assertSame([
                'email' => $address,
                'normalized' => $canonical,
                'digest' => $digest,
            ], $model->getAttributes());
            if ($cast === EmailCast::class) {
                self::assertSame($canonical, $model->email->canonical());
                self::assertSame($digest, $model->email->fingerprint());
            } else {
                self::assertSame($address, $model->email);
            }
        }
    }

    public function testReadingFullCastNeverAddsOrRewritesDerivedColumns(): void
    {
        $model = $this->model(EmailCast::class . ':full');
        $model->setRawAttributes(['id' => 1], sync: true);
        self::assertNull($model->email);
        self::assertSame(['id' => 1], $model->toArray());
        self::assertFalse($model->isDirty());

        foreach ([[], ['email_canonical' => 'old', 'email_fingerprint' => 'old']] as $derived) {
            $raw = ['email' => self::ADDRESS] + $derived;
            $model->setRawAttributes($raw, sync: true);

            self::assertSame('janedoe@gmail.com', $model->email->canonical());
            self::assertSame($raw, $model->toArray());
            self::assertSame($raw, $model->getAttributes());
            self::assertFalse($model->isDirty());
        }
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testFullCastsRoundTripThroughSqlite(): void
    {
        $this->configure(['fingerprint_key' => self::KEY]);
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE contacts (
            id INTEGER PRIMARY KEY, email TEXT, email_canonical TEXT, email_fingerprint TEXT
        )');
        $resolver = new ConnectionResolver(['test' => $connection]);
        $resolver->setDefaultConnection('test');
        $previous = Model::getConnectionResolver();
        Model::setConnectionResolver($resolver);
        try {
            foreach (self::CASTS as $cast) {
                $model = $this->model($cast . ':full')->setTable('contacts');
                $model->email = $this->validator()->parse(self::ADDRESS);
                $model->save();
                $model->refresh();
                self::assertSame(self::ADDRESS, (string) $model->email);
                self::assertSame($cast === EmailCast::class, $model->email instanceof Email);
                self::assertSame('janedoe@gmail.com', $model->email_canonical);
                self::assertSame('c262e6a69656c785042642a12b70b77d', $model->email_fingerprint);
                self::assertFalse($model->isDirty());

                $model->email = null;
                $model->save();
                $model->refresh();
                self::assertNull($model->email);
                self::assertNull($model->email_canonical);
                self::assertNull($model->email_fingerprint);
            }
        } finally {
            if ($previous === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($previous);
            }
        }
    }

    public function testForeignKeyCannotSupplyAMissingApplicationKey(): void
    {
        $foreign = $this->validator(['fingerprint_key' => self::KEY])->parse(self::ADDRESS);
        $model = $this->model(EmailCast::class . ':full');
        $this->expectException(LogicException::class);
        $model->email = $foreign;
    }

    public function testMalformedAddressFailsLocalValidation(): void
    {
        $this->expectException(EmailValidationException::class);
        $this->model(EmailInboundCast::class)->email = 'invalid';
    }

    #[DataProvider('invalidAssignments')]
    public function testInvalidInputOrColumnConfigurationIsRejected(string $suffix, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->model(EmailCast::class . $suffix)->email = $value;
    }

    public static function invalidAssignments(): iterable
    {
        yield 'array' => ['', ['original' => self::ADDRESS]];
        yield 'number' => ['', 42];
        yield 'unrelated object' => ['', new Stringable(self::ADDRESS)];
        foreach (['other', 'original,a,b', 'full,a', 'full,a,b,c', 'full,,b', 'full,a,foo.bar',
            'full,EMAIL,b', 'full,a,email', 'full,a,A'] as $options) {
            yield $options => [':' . $options, null];
        }
    }

    private function configure(array $config): void
    {
        Container::getInstance()->instance(EmailValidator::class, $this->validator($config));
    }

    private function validator(array $config = []): EmailValidator
    {
        return new EmailValidator($config, new MailDomainChecker(static function () {
            self::fail('Casting must never query DNS.');
        }));
    }

    private function model(string $cast, string $key = 'email'): Model
    {
        $model = new class extends Model {
            public $timestamps = false;
        };

        return $model->mergeCasts([$key => $cast]);
    }
}

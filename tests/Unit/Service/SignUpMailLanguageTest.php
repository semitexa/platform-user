<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Mail\Domain\Contract\MailServiceInterface;
use Semitexa\Mail\Domain\Enum\MailDispatchStatus;
use Semitexa\Mail\Domain\Model\MailDispatchResult;
use Semitexa\Mail\Domain\Model\MailEnvelope;
use Semitexa\Mail\Domain\Model\MailSendOptions;
use Semitexa\Platform\User\Application\Service\MailSignUpMailer;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/** The sign-up mails speak the language of the page the person signed up on, and name the service the project named. */
final class SignUpMailLanguageTest extends TestCase
{
    private const string PACKS = __DIR__ . '/../../../src/Application/View/locales';

    /** @var list<MailEnvelope> */
    private array $sent = [];

    /** One for the process each: what others left in them goes back, unset where it was. */
    private const array SHARED = [Translator::class, LocaleContextStore::class, PerRequestStateRegistry::class];

    /** @var array<class-string, array<string, mixed>> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::SHARED as $class) {
            $this->before[$class] = (new \ReflectionClass($class))->getStaticProperties();
        }
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->before as $class => $properties) {
            foreach ($properties as $property => $value) {
                (new \ReflectionProperty($class, $property))->setValue(null, $value);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function ukrainian(): iterable
    {
        yield 'as the address says it' => ['uk'];
        yield 'with a region, as a browser does' => ['uk-UA'];
    }

    #[Test]
    #[DataProvider('ukrainian')]
    public function a_person_who_signed_up_in_ukrainian_reads_both_mails_in_ukrainian(string $locale): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale($locale);

        $this->sendBoth('Semitexa Cloud');

        self::assertSame(['Підтвердьте акаунт у сервісі Semitexa Cloud', 'Ви вже маєте акаунт у сервісі Semitexa Cloud'], $this->subjects());
        self::assertStringStartsWith("Хтось зареєструвався у сервісі Semitexa Cloud з цією адресою.\n", (string) $this->sent[0]->textBody);
        self::assertStringContainsString('протягом 2 год', (string) $this->sent[0]->textBody);
        self::assertStringContainsString("\nhttps://cloud.example/confirm?token=t-1\n", (string) $this->sent[0]->textBody);
        self::assertStringContainsString("\n\nУвійти: https://cloud.example/os/login\n", (string) $this->sent[1]->textBody);
        self::assertCount(2, $this->sent);
        foreach ($this->sent as $mail) {
            $words = str_replace(['Semitexa Cloud', 'https://cloud.example/confirm?token=t-1', 'https://cloud.example/os/login'], '', $mail->subject . $mail->textBody);
            self::assertNotSame('', trim($words), 'the mail was read');
            self::assertDoesNotMatchRegularExpression('/[A-Za-z{}]/', $words, 'nothing is left in English, and no place is left unfilled');
        }
    }

    /** The link bound to a browser asks for no password there, and the mail says where that is. */
    #[Test]
    public function the_mail_says_where_the_link_needs_no_password(): void
    {
        $this->loadPacks();
        $bound = str_repeat('r', 43) . str_repeat('m', 32);
        foreach (['uk' => ['Протягом години в тому браузері, де ви реєструвалися', 'попросить ще й пароль'], 'en' => ['Within an hour, in the browser you signed up in', 'also asks for the password']] as $language => $said) {
            LocaleContextStore::setLocale($language);
            $this->sent = [];
            $this->sendBoth('Semitexa Cloud', $bound);
            $this->sendBoth('Semitexa Cloud');

            self::assertCount(4, $this->sent);
            self::assertCount(2, $said);
            self::assertNotSame('', (string) $this->sent[2]->textBody);
            foreach ($said as $words) {
                self::assertStringContainsString($words, (string) $this->sent[0]->textBody);
                self::assertStringNotContainsString($words, (string) $this->sent[2]->textBody, 'a link of no browser');
            }
            self::assertStringContainsString("\nhttps://cloud.example/confirm?token={$bound}\n", (string) $this->sent[0]->textBody);
            self::assertSame($this->sent[2]->subject, $this->sent[0]->subject);
            self::assertTrue($this->sent[0]->sensitive, 'the live link is not kept');
        }
    }

    /** The site falls back to a language these mails have no words in either: no key may reach a person. */
    #[Test]
    public function with_no_words_in_the_language_the_mails_are_in_english(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('it');
        LocaleContextStore::setFallbackLocale('de');

        $this->sendBoth('Teatro');

        self::assertSame(['Confirm your account at Teatro', 'You already have an account at Teatro'], $this->subjects());
        self::assertStringStartsWith("Someone signed up at Teatro with this address.\n", (string) $this->sent[0]->textBody);
    }

    /** As its pages do: a site that falls back to Ukrainian shows an Italian the page in Ukrainian too. */
    #[Test]
    public function with_no_words_in_the_language_the_mails_speak_the_site_s_fallback(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('it');
        LocaleContextStore::setFallbackLocale('uk');

        $this->sendBoth('Teatro');

        self::assertSame(['Підтвердьте акаунт у сервісі Teatro', 'Ви вже маєте акаунт у сервісі Teatro'], $this->subjects());
    }

    /** A process that loaded no catalog, such as a command of the project's own. */
    #[Test]
    public function with_no_catalog_the_mails_are_in_the_english_shipped_here(): void
    {
        LocaleContextStore::setLocale('uk');

        $this->sendBoth('');

        self::assertSame(['Confirm your account', 'You already have an account'], $this->subjects());
        self::assertStringStartsWith("Someone signed up with this address.\n", (string) $this->sent[0]->textBody);
    }

    /** What the project adds: a language this package has none of. */
    #[Test]
    public function a_project_adds_a_language_with_its_own_texts(): void
    {
        $this->loadPacks();
        Translator::getCatalog()->addMessages('it', 'Theatre', ['platform-user.mail.sign-up.subject' => 'Conferma il tuo account{{at}}', 'platform-user.mail.at' => ' su {{service}}']);
        LocaleContextStore::setLocale('it');

        $this->sendBoth('Teatro');

        self::assertSame('Conferma il tuo account su Teatro', $this->sent[0]->subject);

        // A pack of one region is for that region only.
        Translator::getCatalog()->addMessages('it-CH', 'Theatre', ['platform-user.mail.sign-up.subject' => 'Confermi il suo account{{at}}', 'platform-user.mail.at' => ' presso {{service}}']);
        LocaleContextStore::setLocale('it-CH');
        $this->sendBoth('Teatro');
        self::assertSame('Confermi il suo account presso Teatro', $this->sent[2]->subject);
    }

    /** A name is what the project typed, not a place to fill. */
    #[Test]
    public function a_service_named_like_a_place_to_fill_is_mailed_as_it_is(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('en');

        $this->sendBoth('{{link}}');

        self::assertSame('Confirm your account at {{link}}', $this->sent[0]->subject);
        self::assertStringContainsString('Someone signed up at {{link}} with this address.', (string) $this->sent[0]->textBody);
        self::assertSame(1, substr_count((string) $this->sent[0]->textBody, 'token=t-1'));
    }

    #[Test]
    public function every_pack_has_every_text_with_the_same_places_to_fill(): void
    {
        $english = self::pack('en');
        self::assertNotSame([], $english);
        $places = static function (string $text): array {
            preg_match_all('/\{\{[a-z]+\}\}/', $text, $found);
            sort($found[0]);

            return $found[0];
        };
        foreach (glob(self::PACKS . '/*.json') ?: [] as $file) {
            $pack = self::pack(basename($file, '.json'));
            self::assertSame(array_keys($english), array_keys($pack), $file);
            self::assertSame(array_map($places, $english), array_map($places, $pack), $file);
        }
    }

    private function loadPacks(): void
    {
        foreach (['en', 'uk'] as $language) {
            Translator::getCatalog()->addMessages($language, 'platform-user', self::pack($language));
        }
    }

    /** @return array<string, string> */
    private static function pack(string $language): array
    {
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents(self::PACKS . "/{$language}.json"), true, flags: JSON_THROW_ON_ERROR);

        return $pack;
    }

    /** @return list<string> */
    private function subjects(): array
    {
        return array_map(static fn (MailEnvelope $mail): string => (string) $mail->subject, $this->sent);
    }

    private function sendBoth(string $service, string $token = 't-1'): void
    {
        $names = new class ($service) implements ProductNameInterface {
            public function __construct(private string $service) {}
            public function of(?string $tenantId): string { return $this->service; }
        };
        $sent = &$this->sent;
        $mail = new class ($sent) implements MailServiceInterface {
            /** @param list<MailEnvelope> $sent */
            public function __construct(private array &$sent) {}
            public function send(MailEnvelope $envelope, ?MailSendOptions $options = null): MailDispatchResult
            {
                $this->sent[] = $envelope;

                return new MailDispatchResult(MailDispatchStatus::Queued);
            }
        };
        $mailer = new MailSignUpMailer();
        foreach (['verifyUrl' => 'https://cloud.example/confirm?token={token}', 'signInUrl' => 'https://cloud.example/os/login', 'mail' => $mail, 'productName' => $names] as $property => $value) {
            (new \ReflectionProperty(MailSignUpMailer::class, $property))->setValue($mailer, $value);
        }
        $user = new PlatformUser(id: '0192f6a0-0000-7000-8000-00000000000a', email: 'ada@cloud.test', passwordHash: 'x', displayName: 'Ada', tenantId: 'cloud');
        $mailer->sendVerificationLink($user, $token, new \DateTimeImmutable('+2 hours'));
        $mailer->sendAlreadyRegistered($user);
    }
}

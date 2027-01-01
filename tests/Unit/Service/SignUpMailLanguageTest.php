<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    private string $localeBefore = '';

    private string $fallbackBefore = '';

    protected function setUp(): void
    {
        $this->localeBefore = LocaleContextStore::getLocale();
        $this->fallbackBefore = LocaleContextStore::getFallbackLocale();
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setLocale($this->localeBefore);
        LocaleContextStore::setFallbackLocale($this->fallbackBefore);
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

    /** The site falls back to a language these mails have no words in either: no key may reach a person. */
    #[Test]
    public function with_no_words_in_the_language_the_mails_are_in_english(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('it');
        LocaleContextStore::setFallbackLocale('it');

        $this->sendBoth('Teatro');

        self::assertSame(['Confirm your account at Teatro', 'You already have an account at Teatro'], $this->subjects());
        self::assertStringStartsWith("Someone signed up at Teatro with this address.\n", (string) $this->sent[0]->textBody);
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

    private function sendBoth(string $service): void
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
        $mailer->sendVerificationLink($user, 't-1', new \DateTimeImmutable('+2 hours'));
        $mailer->sendAlreadyRegistered($user);
    }
}

<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Locale\Domain\Contract\TranslationOverrideProviderInterface;
use Semitexa\Mail\Domain\Contract\MailServiceInterface;
use Semitexa\Mail\Domain\Enum\MailDispatchStatus;
use Semitexa\Mail\Domain\Model\MailDispatchResult;
use Semitexa\Mail\Domain\Model\MailEnvelope;
use Semitexa\Mail\Domain\Model\MailSendOptions;
use Semitexa\Platform\User\Application\Service\AccountMailer;
use Semitexa\Platform\User\Application\Service\MailEmailChangeMailer;
use Semitexa\Platform\User\Application\Service\MailPasswordResetMailer;
use Semitexa\Platform\User\Application\Service\MailSignUpMailer;
use Semitexa\Platform\User\Domain\Contract\AccountLanguageInterface;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Ssr\Application\Service\I18n\Translator;

// verify:accept-test-change SignUpMailLanguageTest became this one: every check of it is here, and the two other mails beside them
/** The mails to an account speak its owner's language, or that of the page it was asked for on, and name the service the project named. */
final class AccountMailLanguageTest extends TestCase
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
    public function with_no_catalog_the_mails_say_what_is_shipped_here(): void
    {
        LocaleContextStore::setLocale('uk-UA');
        $this->sendBoth('');
        LocaleContextStore::setLocale('it');
        $this->sendBoth('');

        self::assertSame(['Підтвердьте акаунт', 'Ви вже маєте акаунт', 'Confirm your account', 'You already have an account'], $this->subjects());
        self::assertStringStartsWith("Someone signed up with this address.\n", (string) $this->sent[2]->textBody);
    }

    #[Test]
    public function a_reset_link_is_mailed_in_the_language_it_was_asked_for_in(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('uk');
        $this->reset('Semitexa Cloud')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));

        self::assertSame(['Скидання пароля у сервісі Semitexa Cloud'], $this->subjects());
        self::assertTrue($this->sent[0]->sensitive, 'the live link is not kept');
        self::assertSame('platform-user.password-reset', $this->sent[0]->mailKey);
        $body = (string) $this->sent[0]->textBody;
        self::assertStringContainsString('протягом 30 хв', $body);
        self::assertStringContainsString("\nhttps://cloud.example/reset?token=t-1\n", $body);
        $words = str_replace(['Semitexa Cloud', 'https://cloud.example/reset?token=t-1'], '', $body);
        self::assertNotSame('', trim($words), 'the mail was read');
        self::assertDoesNotMatchRegularExpression('/[A-Za-z{}]/', $words, 'nothing is left in English, and no place is left unfilled');
    }

    /** Anyone can ask for a link to somebody else's address: its owner reads the mail. */
    #[Test]
    public function the_language_the_account_chose_goes_before_that_of_whoever_asks(): void
    {
        $this->loadPacks();
        LocaleContextStore::setLocale('en');
        $this->reset('Teatro', 'uk')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));
        $this->reset('Teatro', ' ')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));
        $this->reset('Teatro', null)->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));

        self::assertSame(['Скидання пароля у сервісі Teatro', 'Reset your password at Teatro', 'Reset your password at Teatro'], $this->subjects(), 'chosen; none chosen; the choice cannot be read');
    }

    /** The site's own wording, also where it is written for the region only and no pack has the region. */
    #[Test]
    public function the_site_s_own_wording_for_a_region_goes_before_the_bare_language(): void
    {
        Translator::setOverrideProvider(new class implements TranslationOverrideProviderInterface {
            public function override(string $key, string $locale): ?string
            {
                return [$key, $locale] === ['platform-user.mail.password-reset.subject', 'uk-UA'] ? 'Новий пароль{{at}}' : null;
            }
        });
        $this->loadPacks(); // after it: the provider set anew empties the catalog
        $this->reset('Teatro', 'uk-UA')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));
        $this->reset('Teatro', 'uk')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));

        self::assertSame(['Новий пароль у сервісі Teatro', 'Скидання пароля у сервісі Teatro'], $this->subjects());
        self::assertStringContainsString('протягом 30 хв', (string) $this->sent[0]->textBody, 'what the site did not word itself');

        // Also where that region is what the whole site falls back to.
        LocaleContextStore::setFallbackLocale('uk-UA');
        $this->reset('Teatro', 'uk-UA')->sendResetLink(self::user(), 't-1', new \DateTimeImmutable('+30 minutes'));
        self::assertSame('Новий пароль у сервісі Teatro', $this->subjects()[2]);
        self::assertStringContainsString('протягом 30 хв', (string) $this->sent[2]->textBody, 'what the site did not word itself');
    }

    /** An admin made the change, in their own language: an owner who chose none reads the site's. */
    #[Test]
    public function both_addresses_are_told_of_a_change_in_the_owner_s_language_or_the_site_s(): void
    {
        $this->loadPacks();
        LocaleContextStore::setDefaultLocale('uk');
        LocaleContextStore::setLocale('en');
        $changed = self::user()->withEmail('lovelace@new.example');

        $this->changed('Semitexa Cloud')->sendAddressChanged(self::user(), $changed);

        self::assertSame(['ada@cloud.test', 'lovelace@new.example'], array_map(static fn (MailEnvelope $mail): string => $mail->to[0]->email, $this->sent));
        self::assertSame(array_fill(0, 2, 'Адресу вашого акаунта у сервісі Semitexa Cloud змінено'), $this->subjects());
        [$old, $new] = [(string) $this->sent[0]->textBody, (string) $this->sent[1]->textBody];
        self::assertStringContainsString('змінено на l***@new.example.', $old);
        $seen = $old . $this->sent[0]->to[0]->name;
        self::assertNotSame('', $seen);
        self::assertStringNotContainsString('lovelace', $seen, 'the old mailbox may be somebody else\'s by now');
        self::assertStringContainsString('Увійти: https://cloud.example/os/login', $new);
        self::assertStringNotContainsString('ada@', $new);

        $this->changed('Semitexa Cloud', 'en')->sendAddressChanged(self::user(), $changed);
        self::assertSame('The address of your account at Semitexa Cloud has changed', $this->sent[2]->subject);
    }

    #[Test]
    public function a_mailbox_that_cannot_be_written_to_does_not_keep_the_other_from_being_told(): void
    {
        $mailer = $this->changed('Teatro', failsFor: 'ada@cloud.test');
        try {
            $mailer->sendAddressChanged(self::user(), self::user()->withEmail('new@cloud.test'));
            self::fail('the failure is told to whoever logs it');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('was not sent', $e->getMessage());
            self::assertStringNotContainsString('@', $e->getMessage());
        }
        self::assertSame(['ada@cloud.test', 'new@cloud.test'], array_map(static fn (MailEnvelope $mail): string => $mail->to[0]->email, $this->sent));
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
        $mailer = $this->mailer(new MailSignUpMailer(), $service, ['verifyUrl' => 'https://cloud.example/confirm?token={token}', 'signInUrl' => 'https://cloud.example/os/login']);
        $mailer->sendVerificationLink(self::user(), $token, new \DateTimeImmutable('+2 hours'));
        $mailer->sendAlreadyRegistered(self::user());
    }

    /** @param string|null|false $chosen the language the account chose; false for a site that keeps none, null for one that cannot be read */
    private function reset(string $service, string|null|false $chosen = false): MailPasswordResetMailer
    {
        return $this->mailer(new MailPasswordResetMailer(), $service, ['resetUrl' => 'https://cloud.example/reset?token={token}'], $chosen);
    }

    private function changed(string $service, string|null|false $chosen = false, string $failsFor = ''): MailEmailChangeMailer
    {
        return $this->mailer(new MailEmailChangeMailer(), $service, ['signInUrl' => 'https://cloud.example/os/login'], $chosen, $failsFor);
    }

    /**
     * @template T of AccountMailer
     * @param T $mailer
     * @param array<string, string> $settings
     * @return T
     */
    private function mailer(AccountMailer $mailer, string $service, array $settings, string|null|false $chosen = false, string $failsFor = ''): AccountMailer
    {
        $sent = &$this->sent;
        $services = [
            'productName' => new class ($service) implements ProductNameInterface {
                public function __construct(private string $service) {}
                public function of(?string $tenantId): string { return $this->service; }
            },
            'mail' => new class ($sent, $failsFor) implements MailServiceInterface {
                /** @param list<MailEnvelope> $sent */
                public function __construct(private array &$sent, private string $failsFor) {}
                public function send(MailEnvelope $envelope, ?MailSendOptions $options = null): MailDispatchResult
                {
                    $this->sent[] = $envelope;

                    return new MailDispatchResult($envelope->to[0]->email === $this->failsFor ? MailDispatchStatus::Failed : MailDispatchStatus::Queued);
                }
            },
        ];
        if ($chosen !== false) {
            $services['languages'] = new class ($chosen) implements AccountLanguageInterface {
                public function __construct(private ?string $chosen) {}
                public function of(PlatformUser $user): string { return $this->chosen ?? throw new \RuntimeException('no settings'); }
            };
        }
        foreach ($services + $settings as $property => $value) {
            (new \ReflectionProperty($mailer, $property))->setValue($mailer, $value);
        }

        return $mailer;
    }

    private static function user(): PlatformUser
    {
        return new PlatformUser(id: '0192f6a0-0000-7000-8000-00000000000a', email: 'ada@cloud.test', passwordHash: 'x', tenantId: 'cloud');
    }
}

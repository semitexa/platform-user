<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Domain\Contract\MailServiceInterface;
use Semitexa\Mail\Domain\Enum\MailDispatchStatus;
use Semitexa\Mail\Domain\Model\MailDispatchResult;
use Semitexa\Mail\Domain\Model\MailEnvelope;
use Semitexa\Mail\Domain\Model\MailSendOptions;
use Semitexa\Platform\User\Application\Service\ProductName;
use Semitexa\Platform\User\Application\Service\MailPasswordResetMailer;
use Semitexa\Platform\User\Application\Service\MailSignUpMailer;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * The mails an account gets name the product of its own site, and no other
 * (tk-osbase-product-branding, scenario 1); with none set they read as before.
 */
final class ProductNameInMailsTest extends TestCase
{
    /** @var list<MailEnvelope> */
    private array $sent = [];

    #[Test]
    public function every_account_mail_names_the_product_of_the_account_s_site(): void
    {
        $names = new class implements ProductNameInterface {
            public function of(?string $tenantId): string
            {
                return $tenantId === 'museum' ? "Museum\n  Pass" : 'Clinic Desk';
            }
        };
        $signUp = $this->signUp($names);
        $reset = $this->reset($names);

        $signUp->sendVerificationLink(self::user(), 't', new \DateTimeImmutable('+2 hours'));
        $signUp->sendAlreadyRegistered(self::user());
        $reset->sendResetLink(self::user(), 't', new \DateTimeImmutable('+1 hour'));

        self::assertSame(
            ['Confirm your account at Museum Pass', 'You already have an account at Museum Pass', 'Reset your password at Museum Pass'],
            array_map(static fn (MailEnvelope $m): string => (string) $m->subject, $this->sent),
            'one line, its own site\'s name',
        );
        self::assertCount(3, $this->sent);
        foreach ($this->sent as $mail) {
            $whole = (string) $mail->subject . "\n" . $mail->textBody;
            self::assertStringContainsString('at Museum Pass', (string) $mail->textBody, (string) $mail->subject);
            self::assertNotSame('', trim($whole));
            self::assertStringNotContainsString('Clinic Desk', $whole);
            self::assertStringNotContainsString('Semitexa', $whole);
        }
    }

    #[Test]
    public function with_no_name_set_the_mails_read_as_before(): void
    {
        $none = new class implements ProductNameInterface {
            public function of(?string $tenantId): string { return " \n "; }
        };
        $this->signUp($none)->sendVerificationLink(self::user(), 't', new \DateTimeImmutable('+2 hours'));
        $this->reset($none)->sendResetLink(self::user(), 't', new \DateTimeImmutable('+1 hour'));
        $this->reset(null)->sendResetLink(self::user(), 't', new \DateTimeImmutable('+1 hour'));

        self::assertSame(
            ['Confirm your account', 'Reset your password', 'Reset your password'],
            array_map(static fn (MailEnvelope $m): string => (string) $m->subject, $this->sent),
        );
        self::assertStringStartsWith("Someone signed up with this address.\n", (string) $this->sent[0]->textBody);
    }

    #[Test]
    public function a_name_too_long_for_a_subject_is_cut_and_one_line(): void
    {
        self::assertSame(str_repeat('a', ProductName::MAX), ProductName::clean(str_repeat('a', ProductName::MAX + 5)));
        self::assertSame('Two words', ProductName::clean("  Two\r\n\twords "));
        self::assertSame('', ProductName::clean(" \n "));
    }

    /** One binder of the contract, the shell's: a second one here would race it by discovery order. */
    #[Test]
    public function this_package_binds_no_product_name_of_its_own(): void
    {
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $sources[] = $file->getPathname();
            }
        }
        self::assertGreaterThan(20, count($sources), 'the package\'s sources are read');
        foreach ($sources as $file) {
            $source = (string) file_get_contents($file);
            self::assertStringContainsString('<?php', $source, $file);
            self::assertDoesNotMatchRegularExpression('/SatisfiesServiceContract\(of:\s*ProductNameInterface::class/', $source, $file);
        }
    }

    private function signUp(?ProductNameInterface $names): MailSignUpMailer
    {
        $mailer = new MailSignUpMailer();
        (new \ReflectionProperty(MailSignUpMailer::class, 'verifyUrl'))->setValue($mailer, 'https://museum.example/verify?token={token}');
        (new \ReflectionProperty(MailSignUpMailer::class, 'signInUrl'))->setValue($mailer, '');
        (new \ReflectionProperty(MailSignUpMailer::class, 'mail'))->setValue($mailer, $this->mail());
        if ($names !== null) {
            (new \ReflectionProperty(MailSignUpMailer::class, 'productName'))->setValue($mailer, $names);
        }

        return $mailer;
    }

    private function reset(?ProductNameInterface $names): MailPasswordResetMailer
    {
        $mailer = new MailPasswordResetMailer();
        (new \ReflectionProperty(MailPasswordResetMailer::class, 'resetUrl'))->setValue($mailer, 'https://museum.example/reset?token={token}');
        (new \ReflectionProperty(MailPasswordResetMailer::class, 'mail'))->setValue($mailer, $this->mail());
        if ($names !== null) {
            (new \ReflectionProperty(MailPasswordResetMailer::class, 'productName'))->setValue($mailer, $names);
        }

        return $mailer;
    }

    private function mail(): MailServiceInterface
    {
        $sent = &$this->sent;

        return new class ($sent) implements MailServiceInterface {
            /** @param list<MailEnvelope> $sent */
            public function __construct(private array &$sent) {}
            public function send(MailEnvelope $envelope, ?MailSendOptions $options = null): MailDispatchResult
            {
                $this->sent[] = $envelope;

                return new MailDispatchResult(MailDispatchStatus::Queued);
            }
        };
    }

    private static function user(): PlatformUser
    {
        return new PlatformUser(id: '0192f6a0-0000-7000-8000-00000000000a', email: 'ada@museum.test', passwordHash: 'x', displayName: 'Ada', tenantId: 'museum');
    }
}

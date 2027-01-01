<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * What the mails to an account say, in one language. The text is the catalog's (`platform-user.mail.*`): this
 * package's English and Ukrainian, a language a project adds, a site's own wording. To a language without words
 * it speaks the site's LOCALE_FALLBACK, as its pages do, then English; with none of them in the catalog, what
 * this package ships: a key is never mailed.
 */
final class AccountMailText
{
    private const string ENGLISH = 'en';
    private const string MODULE = 'platform-user.';

    /**
     * @param array<string, string|int> $params by the bare name: ['hours' => 24] for "{{hours}} hours"
     * @param string $language '' is the one the request speaks
     */
    public static function say(string $key, #[\SensitiveParameter] array $params = [], string $language = ''): string
    {
        $values = [];
        foreach ($params as $name => $value) {
            $values['{{' . $name . '}}'] = (string) $value;
        }

        // In one pass: a name that itself reads like a place to fill stays what it is.
        return strtr(self::text($key, $language), $values);
    }

    private static function text(string $key, string $language): string
    {
        $asked = self::MODULE . $key;
        $language = $language !== '' ? $language : LocaleContextStore::getLocale();
        try {
            $translator = Translator::getService();
            foreach (array_unique([self::named($asked, $language), self::ENGLISH]) as $candidate) {
                $text = $translator->trans($asked, [], $candidate);
                if ($text !== $asked) {
                    return $text;
                }
            }
        } catch (\Throwable) {
            // No catalog in this process: what is shipped, below.
        }

        return self::shipped($key, self::bare($language)) ?? self::shipped($key, self::ENGLISH)
            ?? throw new \LogicException("The account mails have no text '{$key}'.");
    }

    /**
     * The region itself where it has words of its own, in its pack or the site's own wording ('pt-BR'), else the
     * bare language, 'uk' of 'uk-UA'. For a region it has no words in the translator answers in the fallback, and
     * for the fallback itself with the key: neither is a reason to pass the bare language by.
     */
    private static function named(string $key, string $language): string
    {
        $say = static fn (string $locale): string => Translator::getService()->trans($key, [], $locale);
        $fallback = LocaleContextStore::getFallbackLocale();

        return $say($language) !== ($language === $fallback ? $key : $say($fallback)) ? $language : self::bare($language);
    }

    private static function bare(string $language): string
    {
        return strtolower(substr($language, 0, strcspn($language, '-_')));
    }

    private static function shipped(string $key, string $language): ?string
    {
        $file = dirname(__DIR__) . "/View/locales/{$language}.json";
        $pack = preg_match('/^[a-z]{2,3}$/', $language) === 1 && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $text = is_array($pack) ? $pack[$key] ?? null : null;

        return is_string($text) ? $text : null;
    }
}

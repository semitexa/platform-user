<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Ssr\Application\Service\I18n\Translator;

/**
 * What the sign-up mails say, in the language the request speaks: whoever signs up reads the page and then
 * the mail in one language. The text is the catalog's (`platform-user.mail.*`: this package's own packs, a
 * project's, a site's own wording), else the English this package ships: a key is never mailed.
 */
final class SignUpMailText
{
    private const string ENGLISH = 'en';
    private const string MODULE = 'platform-user.';

    /** @param array<string, string|int> $params by the bare name: ['hours' => 24] for "{{hours}} hours" */
    public static function say(string $key, array $params = []): string
    {
        $values = [];
        foreach ($params as $name => $value) {
            $values['{{' . $name . '}}'] = (string) $value;
        }

        // In one pass: a name that itself reads like a place to fill stays what it is.
        return strtr(self::text($key), $values);
    }

    private static function text(string $key): string
    {
        $asked = self::MODULE . $key;
        try {
            $translator = Translator::getService();
            foreach (array_unique([self::language(), self::ENGLISH]) as $language) {
                $text = $translator->trans($asked, [], $language);
                if ($text !== $asked) {
                    return $text;
                }
            }
        } catch (\Throwable) {
            // No catalog in this process: the English below.
        }

        $shipped = json_decode((string) file_get_contents(dirname(__DIR__) . '/View/locales/en.json'), true);
        $english = is_array($shipped) ? $shipped[$key] ?? null : null;

        return is_string($english) ? $english : throw new \LogicException("The sign-up mails have no text '{$key}'.");
    }

    /** The bare one: 'uk' of 'uk-UA', as packs are named. */
    private static function language(): string
    {
        $locale = strtolower(trim(LocaleContextStore::getLocale()));

        return substr($locale, 0, strcspn($locale, '-_'));
    }
}

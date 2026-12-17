<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

/**
 * How a product name is held to a subject line. No implementation of
 * {@see \Semitexa\Platform\User\Domain\Contract\ProductNameInterface} ships here: a shell
 * with per-site settings binds the one contract (semitexa/os does), so no two packages race
 * for it; with none bound the mails name no product.
 */
final class ProductName
{
    /** Longer is a sentence, not a name: a subject line stays readable. */
    public const int MAX = 60;

    /** A name fit for a subject line: one line, trimmed, at most MAX characters. */
    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_strlen($name) > self::MAX ? rtrim(mb_substr($name, 0, self::MAX)) : $name;
    }
}

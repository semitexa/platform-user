<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Platform\User\Domain\Contract\ProductNameInterface;

/** One product name for every site, from PRODUCT_NAME; none when it is unset. */
#[SatisfiesServiceContract(of: ProductNameInterface::class)]
final class EnvProductName implements ProductNameInterface
{
    /** Longer is a sentence, not a name: a subject line stays readable. */
    public const int MAX = 60;

    #[Config(env: 'PRODUCT_NAME', default: '')]
    protected string $name = '';

    public function of(?string $tenantId): string
    {
        return self::clean($this->name);
    }

    /** A name fit for a subject line: one line, trimmed, at most MAX characters. */
    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_strlen($name) > self::MAX ? rtrim(mb_substr($name, 0, self::MAX)) : $name;
    }
}

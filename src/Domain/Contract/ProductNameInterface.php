<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

/**
 * The name of the product a site's accounts belong to, as people read it: in the subject and
 * body of the mails sent to an account, and wherever a shell introduces itself.
 *
 * '' means no name is set; a mail then reads as it always did, naming nothing. Nothing in
 * this package binds it: the shell that keeps per-site settings does (semitexa/os, from its
 * site settings with PRODUCT_NAME as the default). Unbound, the mails name no product.
 */
interface ProductNameInterface
{
    public function of(?string $tenantId): string;
}

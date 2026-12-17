<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

/**
 * The name of the product a site's accounts belong to, as people read it: in the subject and
 * body of the mails sent to an account, and wherever a shell introduces itself.
 *
 * '' means no name is set; a mail then reads as it always did, naming nothing. The bundled
 * {@see \Semitexa\Platform\User\Application\Service\EnvProductName} takes it from PRODUCT_NAME
 * for every site; a shell with per-site settings binds its own.
 */
interface ProductNameInterface
{
    public function of(?string $tenantId): string;
}

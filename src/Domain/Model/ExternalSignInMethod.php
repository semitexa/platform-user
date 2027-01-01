<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Model;

/** One account of an outside provider connected to an account here, as its owner sees it. */
final readonly class ExternalSignInMethod
{
    public function __construct(
        /** A random one, to disconnect it by. */
        public string $id,
        /** The adapter's id: 'github'. */
        public string $provider,
        /** The provider's server: 'https://gitlab.com'. */
        public string $issuer,
        /** What the provider called the person, and the address it had, when it was connected. */
        public string $name,
        public string $address,
        public \DateTimeImmutable $connectedAt,
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Contract;

use Semitexa\Platform\User\Domain\Exception\EmailChangeRefusedException;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

interface PlatformUserRepositoryInterface
{
    public function findById(string $id): ?PlatformUser;

    /**
     * Resolve one sign-in candidate.
     *
     * A null tenant means "any tenant": the caller has no site context yet and
     * accepts a match only when it is unambiguous — an email registered against
     * two tenants returns null rather than guessing which site to let them into.
     */
    public function findByEmail(string $email, ?string $tenantId = null): ?PlatformUser;

    /** @return list<PlatformUser> */
    public function findAll(?string $tenantId = null, bool $includeDisabled = false): array;

    /**
     * @throws EmailChangeRefusedException another account that signs in where $user does has the address: the store
     *     of this package asks at the write itself. One that does not leaves two written at once to each other.
     */
    public function save(PlatformUser $user): void;

    /** @throws EmailChangeRefusedException as save(), when $user was given an address, made an owner or let in */
    public function update(PlatformUser $user): void;

    public function delete(string $id): void;
}

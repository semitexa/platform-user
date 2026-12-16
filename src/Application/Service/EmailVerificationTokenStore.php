<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;

/**
 * Sign-up confirmation links in `platform_user_email_verification`
 * (EmailVerificationTokenResourceModel), apart from reset links so that a
 * password change does not revoke them; how a link is kept is
 * {@see SingleUseTokenStore}'s.
 */
#[AsService]
final class EmailVerificationTokenStore extends SingleUseTokenStore
{
    public const string TABLE = 'platform_user_email_verification';
}

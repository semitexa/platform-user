<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Application\Service;

use Semitexa\Core\Attribute\AsService;

/**
 * Password-reset links in `platform_user_password_reset`
 * (PasswordResetTokenResourceModel); how a link is kept is
 * {@see SingleUseTokenStore}'s.
 */
#[AsService]
final class PasswordResetTokenStore extends SingleUseTokenStore
{
    public const string TABLE = 'platform_user_password_reset';
}

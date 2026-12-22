<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

/** An owner may not act as this user, or not like this; the message says why, for the owner to read. */
final class ActRefusedException extends \DomainException {}

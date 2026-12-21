<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

/**
 * A change to app access that is not made: who asked may not make it, or what it names cannot be
 * given. The message is for the person who asked; nothing was written.
 */
final class AppAccessRefusedException extends \InvalidArgumentException
{
}

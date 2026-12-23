<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

/** The account's email may not become this one; the message says why, for whoever asked to read. */
final class EmailChangeRefusedException extends \DomainException {}

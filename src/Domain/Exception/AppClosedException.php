<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Exception;

use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Http\CarriesResponseHeadersInterface;

/**
 * A route of an app the person may not open on this site: answered as 403.
 *
 * One message whatever the reason (off, restricted without a grant, a store that cannot be read,
 * an app the code got wrong), so the answer does not say which. The X-Os-App-Closed header names
 * the app, for a shell that closes its window.
 */
final class AppClosedException extends AccessDeniedException implements CarriesResponseHeadersInterface
{
    public const HEADER = 'X-Os-App-Closed';
    public const MESSAGE = 'This app is not open on this site.';

    /** The header's value for a route whose app cannot be named (a #[PartOfApp] naming no app). */
    public const UNNAMED = '-';

    /** @param string|null $app the app's #[AsApp] name; null when the route's app cannot be named */
    public function __construct(
        public readonly ?string $app = null,
    ) {
        parent::__construct(self::MESSAGE);
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        // Percent-encoded: a name is free text, a header value is not.
        return [self::HEADER => $this->app === null || $this->app === '' ? self::UNNAMED : rawurlencode($this->app)];
    }
}

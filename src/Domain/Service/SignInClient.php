<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Service;

/**
 * A coarse name for the client a session signed in from, "Firefox on Linux",
 * so a person can tell their sessions apart. Never the raw User-Agent: it is
 * long, it is the visitor's to fake, and a version string adds nothing a
 * person needs to recognise their own browser.
 */
final class SignInClient
{
    /**
     * Checked in order: Edge and Opera say "Chrome" too, Chrome says
     * "Safari"; on iOS and Android the browsers name themselves with their
     * own tokens (CriOS, FxiOS, EdgiOS, EdgA) beside "Safari".
     */
    private const BROWSERS = [
        'Edg/' => 'Edge',
        'EdgA/' => 'Edge',
        'EdgiOS/' => 'Edge',
        'OPR/' => 'Opera',
        'Firefox/' => 'Firefox',
        'FxiOS/' => 'Firefox',
        'CriOS/' => 'Chrome',
        'Chrome/' => 'Chrome',
        'Chromium/' => 'Chromium',
        'Safari/' => 'Safari',
    ];

    /** Checked in order: Android says "Linux", iOS says "Mac OS X". */
    private const SYSTEMS = [
        'Android' => 'Android',
        'iPhone' => 'iOS',
        'iPad' => 'iPadOS',
        'Windows' => 'Windows',
        'Mac OS X' => 'macOS',
        'CrOS' => 'ChromeOS',
        'Linux' => 'Linux',
    ];

    public static function describe(?string $userAgent): string
    {
        $agent = (string) $userAgent;
        $browser = self::first(self::BROWSERS, $agent);
        $system = self::first(self::SYSTEMS, $agent);

        return match (true) {
            $browser !== null && $system !== null => $browser . ' on ' . $system,
            $browser !== null => $browser,
            $system !== null => 'A browser on ' . $system,
            default => 'Another client',
        };
    }

    /** @param array<string, string> $names */
    private static function first(array $names, string $agent): ?string
    {
        foreach ($names as $needle => $name) {
            if (str_contains($agent, $needle)) {
                return $name;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Semitexa\Platform\User\Domain\Enum;

/**
 * The window a usage counter is read over, in UTC. A period that has ended
 * stays readable (ask with a moment inside it); the next one starts at zero.
 */
enum UsagePeriod: string
{
    case Day = 'day';
    case Month = 'month';
    case AllTime = 'all';

    /**
     * The period holding $at: [start, end), both null for all time.
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    public function range(\DateTimeImmutable $at): array
    {
        $at = $at->setTimezone(new \DateTimeZone('UTC'));

        if ($this === self::AllTime) {
            return [null, null];
        }
        if ($this === self::Day) {
            $start = $at->setTime(0, 0);

            return [$start, $start->add(new \DateInterval('P1D'))];
        }
        $start = $at->setDate((int) $at->format('Y'), (int) $at->format('n'), 1)->setTime(0, 0);

        return [$start, $start->add(new \DateInterval('P1M'))];
    }
}

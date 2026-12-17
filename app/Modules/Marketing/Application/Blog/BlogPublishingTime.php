<?php

namespace App\Modules\Marketing\Application\Blog;

use DateTimeImmutable;
use DateTimeZone;

final class BlogPublishingTime
{
    private const Zone = 'America/Los_Angeles';

    public static function localDay(string $utc): string
    {
        return (new DateTimeImmutable($utc))->setTimezone(new DateTimeZone(self::Zone))->format('Y-m-d');
    }

    /** Local calendar days, not 24-hour UTC increments through DST. */
    public static function nextAvailable(DateTimeImmutable $now, array $occupiedDays): string
    {
        $slot = new DateTimeImmutable(self::nextSlot($now->modify('+120 seconds')));
        $slot = $slot->setTimezone(new DateTimeZone(self::Zone));
        $occupied = array_fill_keys($occupiedDays, true);
        for ($i = 0; $i < 366; $i++, $slot = $slot->modify('+1 day')) {
            if (! isset($occupied[$slot->format('Y-m-d')])) {
                return $slot->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            }
        }

        throw new \RuntimeException('BLOG_CALENDAR_UNAVAILABLE');
    }

    public static function nextSlot(DateTimeImmutable $now): string
    {
        $local = $now->setTimezone(new DateTimeZone(self::Zone));
        $slot = $local->setTime(18, 0, 0);
        if ($slot <= $local) {
            $slot = $slot->modify('+1 day');
        }

        return $slot->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}

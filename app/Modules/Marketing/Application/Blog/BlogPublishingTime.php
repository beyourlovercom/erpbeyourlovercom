<?php

namespace App\Modules\Marketing\Application\Blog;

use DateTimeImmutable;
use DateTimeZone;

final class BlogPublishingTime
{
    public static function nextSlot(DateTimeImmutable $now): string
    {
        $local = $now->setTimezone(new DateTimeZone('America/Los_Angeles'));
        $slot = $local->setTime(18, 0, 0);
        if ($slot <= $local) {
            $slot = $slot->modify('+1 day');
        }

        return $slot->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}

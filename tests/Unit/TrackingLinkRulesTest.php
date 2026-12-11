<?php

namespace Tests\Unit;

use App\Modules\Logistics\Application\TrackingLinkRules;
use PHPUnit\Framework\TestCase;

final class TrackingLinkRulesTest extends TestCase
{
    public function test_only_fixed_https_templates_are_accepted(): void
    {
        foreach (['https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_number}',
            'https://track.4px.com/#/result/0/{tracking_number}'] as $url) {
            self::assertTrue(TrackingLinkRules::validTemplate($url));
        }
        foreach (['javascript:{tracking_number}', 'http://example.com/{tracking_number}',
            'https://{tracking_number}.example.com/path', 'https://user@example.com/{tracking_number}',
            'https://example.com/path', 'https://example.com/{tracking_number}/{tracking_number}',
            'https://example.com:123/{tracking_number}'] as $url) {
            self::assertFalse(TrackingLinkRules::validTemplate($url), $url);
        }
    }
}

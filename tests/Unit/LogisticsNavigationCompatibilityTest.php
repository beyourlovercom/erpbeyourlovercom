<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class LogisticsNavigationCompatibilityTest extends TestCase
{
    public function test_progress_bookmarks_and_existing_grid_preferences_remain_addressable(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = file_get_contents($root.'/app/Modules/Logistics/Experience/Routes/web.php');
        $pages = $root.'/resources/js/Pages/Logistics/';
        foreach (['awaiting-tracking'=>'AwaitingTracking', 'in-transit'=>'InTransit',
            'exceptions'=>'Exceptions', 'tingon'=>'TingonFulfillment'] as $slug => $page) {
            self::assertStringContainsString("Route::get('/logistics/$slug'", $routes);
            $source = file_get_contents($pages.$page.'.vue');
            self::assertStringContainsString("grid.logistics.$slug.v1", $source);
        }

        $tingon = file_get_contents($pages.'TingonFulfillment.vue');
        foreach (['pending', 'brand', 'all', 'sent', 'stockout', 'exceptions'] as $view) {
            self::assertMatchesRegularExpression("/key\\s*:\\s*['\"]{$view}['\"]/", $tingon);
        }
    }
}

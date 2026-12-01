<?php

namespace App\Modules\Orders\Application;

use Illuminate\Contracts\Auth\Authenticatable;

/** Role-based authorization; Production feature switches remain independent emergency gates. */
final class OrderOmsAvailability
{
    public static function grid(?Authenticatable $actor): bool
    {
        return $actor !== null && $actor->can('orders.view')
            && (! app()->environment('production') || config('oms_grid.production_enabled') === true);
    }

    public static function export(?Authenticatable $actor): bool
    {
        return self::grid($actor)
            && (! app()->environment('production') || config('oms_grid.production_export_enabled') === true);
    }

    private static function importPermission(?Authenticatable $actor): bool
    {
        return $actor !== null && $actor->can('orders.view') && $actor->can('orders.create')
            && $actor->can('orders.import') && ! KolOrderAccessScope::isKolOnly($actor);
    }

    public static function importPreview(?Authenticatable $actor): bool
    {
        return self::grid($actor) && self::importPermission($actor)
            && (! app()->environment('production')
                || config('oms_grid.production_import_preview_enabled') === true
                || config('oms_grid.production_import_enabled') === true);
    }

    public static function import(?Authenticatable $actor): bool
    {
        return self::grid($actor) && self::importPermission($actor)
            && (! app()->environment('production') || config('oms_grid.production_import_enabled') === true);
    }
}
